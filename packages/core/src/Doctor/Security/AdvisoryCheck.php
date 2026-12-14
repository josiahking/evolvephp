<?php

declare(strict_types=1);

namespace Evolve\Core\Doctor\Security;

use DateTimeImmutable;
use Evolve\Core\Doctor\DoctorCheck;
use Evolve\Core\Doctor\DoctorFinding;
use Evolve\Core\Doctor\DoctorStatus;
use InvalidArgumentException;

/** One advisory against one explicitly supplied observation. */
final readonly class AdvisoryCheck implements DoctorCheck
{
    /** @var list<Advisory> */
    private array $advisories;

    /** @param iterable<mixed> $advisories */
    public function __construct(
        private string $advisoryId,
        iterable $advisories,
        private Evidence $evidence,
        private string $asOf,
        private int $maximumAgeDays = 90,
        private string $target = 'cli',
    ) {
        $parsedDate = DateTimeImmutable::createFromFormat('!Y-m-d', $asOf);
        if (preg_match('/\A[A-Za-z0-9][A-Za-z0-9._-]*\z/', $advisoryId) !== 1
            || ! in_array($target, ['cli', 'web', 'lock'], true)
            || $maximumAgeDays < 0
            || preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $asOf) !== 1
            || $parsedDate === false
            || $parsedDate->format('Y-m-d') !== $asOf
        ) {
            throw new InvalidArgumentException('Malformed advisory check configuration.');
        }

        $items = [];
        foreach ($advisories as $advisory) {
            if (! $advisory instanceof Advisory) {
                throw new InvalidArgumentException('Advisory checks require advisory values.');
            }
            if ($advisory->identifier === $advisoryId) {
                $items[] = $advisory;
            }
        }
        $this->advisories = $items;
    }

    public function identifier(): string
    {
        return 'security.' . strtolower($this->advisoryId) . '.' . $this->target;
    }

    public function run(): DoctorFinding
    {
        if (count($this->advisories) !== 1) {
            return $this->finding(Classification::Unknown, 'Advisory evidence is missing or contradictory.', 'Supply one current, consistent local advisory record.');
        }

        $advisory = $this->advisories[0];
        $asOf = new DateTimeImmutable($this->asOf);
        $dated = new DateTimeImmutable($advisory->date);
        if ($dated > $asOf || $dated->diff($asOf)->days > $this->maximumAgeDays) {
            return $this->finding(Classification::Unknown, 'Advisory evidence is stale or future dated.', 'Supply current dated advisory evidence.');
        }

        if ($advisory->confidence !== 'confirmed') {
            return $this->finding(Classification::Unknown, 'Advisory applicability has not been confirmed.', 'Supply independently confirmed advisory evidence.');
        }

        if ($this->target !== $this->evidence->context
            || ($advisory->kind !== $this->evidence->kind && ! ($advisory->kind === 'extension' && $this->evidence->kind === 'php'))
        ) {
            return $this->finding(Classification::Unknown, 'Independent target runtime or component evidence is unavailable.', 'Supply evidence observed for this target.');
        }

        if ($advisory->kind === 'php' && $advisory->component !== 'php') {
            return $this->finding(Classification::Unknown, 'PHP advisory component is inconsistent.', 'Correct the advisory component.');
        }

        if ($this->target === 'web' && (! $this->evidence->observationVerified || $this->evidence->observationSource === null)) {
            return $this->finding(Classification::Unknown, 'Independent web-runtime provenance is unavailable.', 'Supply verified web-worker observation evidence.');
        }

        if ($this->target === 'web') {
            if ($this->evidence->observationDate === null) {
                return $this->finding(Classification::Unknown, 'Web-runtime observation date is unavailable.', 'Supply a dated web-worker observation.');
            }
            $observed = new DateTimeImmutable($this->evidence->observationDate);
            if ($observed > $asOf || $observed->diff($asOf)->days > $this->maximumAgeDays) {
                return $this->finding(Classification::Unknown, 'Web-runtime observation is stale or future dated.', 'Supply current web-worker observation evidence.');
            }
        }

        if ($advisory->kind !== 'composer') {
            $phpVersion = $this->evidence->kind === 'extension' ? $this->evidence->phpVersion : $this->evidence->version;
            if ($phpVersion === null) {
                return $this->finding(Classification::Unknown, 'Observed PHP runtime version is unavailable.', 'Supply the PHP runtime version alongside extension evidence.');
            }
            if ($this->evidence->supportedBranches === []) {
                return $this->finding(Classification::Unknown, 'PHP support matrix evidence is unavailable.', 'Supply the supported PHP branches.');
            }

            $phpBranch = Advisory::branch($phpVersion);
            if (! in_array($phpBranch, $this->evidence->supportedBranches, true)) {
                return $this->finding(Classification::EndOfLife, 'Observed PHP branch is outside declared support.', 'Use a supported security maintained PHP branch.');
            }
        }

        if ($advisory->kind === 'composer') {
            if ($advisory->component !== $this->evidence->component || $this->evidence->installedVersion !== null && $this->evidence->installedVersion !== $this->evidence->version) {
                return $this->finding(Classification::Unknown, 'Locked and installed dependency identity cannot be reconciled.', 'Supply matching lock and installed dependency identity.');
            }
        } elseif ($advisory->kind === 'extension') {
            if ($this->evidence->kind === 'extension' && $this->evidence->component !== $advisory->component) {
                return $this->finding(Classification::Unknown, 'Extension observation identity does not match the advisory.', 'Supply matching extension identity evidence.');
            }
            if ($this->evidence->kind === 'extension' && isset($this->evidence->extensions[$advisory->component])
                && $this->evidence->extensions[$advisory->component] !== $this->evidence->version) {
                return $this->finding(Classification::Unknown, 'Extension version observations are contradictory.', 'Supply a consistent extension version.');
            }
            if (! array_key_exists($advisory->component, $this->evidence->extensions)) {
                return $this->extensionAbsenceFinding();
            }
        }

        $version = $advisory->kind === 'extension' ? $this->evidence->extensions[$advisory->component] : $this->evidence->version;
        $branch = Advisory::branch($version);
        if (in_array($branch, $advisory->unaffectedBranches, true)) {
            return $this->finding(Classification::NotApplicable, 'Advisory explicitly excludes the observed component branch.');
        }
        if (! isset($advisory->fixedVersionsByBranch[$branch])) {
            return $this->finding(Classification::Unknown, 'Advisory coverage for the observed component branch is unavailable.', 'Supply branch-specific fix or unaffected-branch evidence.');
        }
        $fixedVersion = $advisory->fixedVersionsByBranch[$branch];

        if (version_compare($version, $fixedVersion, '>=')) {
            return $this->finding(Classification::Patched, 'Observed component version contains the stated fix.');
        }


        if ($advisory->kind === 'composer') {
            if ($advisory->sapi !== null || $advisory->extension !== null) {
                return $this->finding(Classification::Unknown, 'Lock evidence cannot establish runtime SAPI or extension exposure.', 'Supply an independent runtime observation.');
            }
            if ($advisory->api !== null) {
                return $this->finding(Classification::ConditionalExposure, 'Lock evidence cannot establish affected API exposure.', 'Verify whether the affected API is used at runtime.');
            }
        }

        if ($this->evidence->backportAdvisory !== null) {
            if ($this->evidence->backportAdvisory !== $advisory->identifier
                || ! $this->evidence->backportVerified
                || $this->evidence->backportSource !== $advisory->source
                || $this->evidence->backportVerificationReference === null
                || $this->evidence->buildIdentity === null
                || trim($this->evidence->buildIdentity) === ''
                || $this->evidence->backportBuildIdentity === null
                || trim($this->evidence->backportBuildIdentity) === ''
                || $this->evidence->backportBuildIdentity !== $this->evidence->buildIdentity
                || $this->evidence->backportVersion !== $version
            ) {
                return $this->finding(Classification::Unknown, 'Claimed vendor backport provenance is unverified.', 'Verify the vendor backport against the advisory source.');
            }

            return $this->finding(Classification::Patched, 'Advisory-specific vendor backport provenance is verified.', backportAccepted: true);
        }

        if ($advisory->extension !== null && ! array_key_exists($advisory->extension, $this->evidence->extensions)) {
            return $this->extensionAbsenceFinding();
        }

        if ($advisory->sapi !== null && $advisory->sapi !== $this->evidence->sapi) {
            return $this->finding(Classification::NotApplicable, 'Affected SAPI does not match observed SAPI.');
        }

        if ($advisory->api !== null) {
            if (! array_key_exists($advisory->api, $this->evidence->apiExposure)) {
                return $this->finding(Classification::ConditionalExposure, 'Affected API exposure has not been established.', 'Verify whether the affected API is used.');
            }
            if (! $this->evidence->apiExposure[$advisory->api]) {
                return $this->finding(Classification::NotApplicable, 'Affected API is not used.');
            }
        }

        return $this->finding(Classification::Vulnerable, 'Observed component version precedes the applicable fix.', sprintf('Apply security fix %s and review the supplied advisory guidance.', $fixedVersion));
    }

    private function extensionAbsenceFinding(): DoctorFinding
    {
        if (! $this->evidence->extensionInventoryComplete) {
            return $this->finding(Classification::Unknown, 'Loaded-extension inventory is incomplete.', 'Supply a complete loaded-extension observation.');
        }

        return $this->finding(Classification::NotApplicable, 'The affected extension is not loaded.');
    }

    private function finding(Classification $classification, string $message, ?string $remediation = null, bool $backportAccepted = false): DoctorFinding
    {
        $status = match ($classification) {
            Classification::Vulnerable, Classification::EndOfLife => DoctorStatus::Fail,
            Classification::Unknown, Classification::ConditionalExposure => DoctorStatus::Warning,
            Classification::Patched, Classification::NotApplicable => DoctorStatus::Pass,
        };

        return new DoctorFinding($this->identifier(), $status, $message, $remediation, $classification, $this->advisories[0] ?? null, $this->evidence, $this->target, $backportAccepted);
    }
}
