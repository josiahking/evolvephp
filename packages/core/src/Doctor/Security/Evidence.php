<?php

declare(strict_types=1);

namespace Evolve\Core\Doctor\Security;

use InvalidArgumentException;

/** Explicit observed identity. Build and deployment strings are retained but never rendered. */
final readonly class Evidence
{
    /**
     * @param list<mixed> $supportedBranches
     * @param array<string, string> $extensions
     * @param array<string, mixed> $apiExposure
     */
    public function __construct(
        public string $kind,
        public string $version,
        public string $sapi,
        public array $supportedBranches,
        public string $context = 'cli',
        public ?string $component = null,
        public array $extensions = [],
        public array $apiExposure = [],
        public ?string $backportAdvisory = null,
        public ?string $backportSource = null,
        public ?string $installedVersion = null,
        public ?string $buildIdentity = null,
        public ?string $deployment = null,
        public bool $backportVerified = false,
        public bool $extensionInventoryComplete = false,
        public ?string $observationSource = null,
        public bool $observationVerified = false,
        public ?string $backportVersion = null,
        public ?string $backportBuildIdentity = null,
        public ?string $backportVerificationReference = null,
        public ?string $phpVersion = null,
        public ?string $observationDate = null,
    ) {
        if (! in_array($kind, ['php', 'extension', 'composer'], true)
            || ! Advisory::validVersion($version)
            || ! in_array($context, ['cli', 'web', 'lock'], true)
            || preg_match('/\A[a-z0-9_-]+\z/', $sapi) !== 1
            || ($component !== null && preg_match('/\A[a-z0-9][a-z0-9._\/-]*\z/', $component) !== 1)
            || ($installedVersion !== null && ! Advisory::validVersion($installedVersion))
            || ($backportAdvisory !== null && preg_match('/\A[A-Za-z0-9][A-Za-z0-9._-]*\z/', $backportAdvisory) !== 1)
            || ($backportSource !== null && preg_match('/\A[A-Za-z0-9][A-Za-z0-9._-]*\z/', $backportSource) !== 1)
            || ($observationSource !== null && preg_match('/\A[A-Za-z0-9][A-Za-z0-9._-]*\z/', $observationSource) !== 1)
            || ($backportVersion !== null && ! Advisory::validVersion($backportVersion))
            || ($phpVersion !== null && ! Advisory::validVersion($phpVersion))
            || ($observationDate !== null && ! self::validDate($observationDate))
            || ($backportVerificationReference !== null && preg_match('/\A[A-Za-z0-9][A-Za-z0-9._-]*\z/', $backportVerificationReference) !== 1)
        ) {
            throw new InvalidArgumentException('Malformed security observation.');
        }

        if ($kind === 'composer') {
            if ($context !== 'lock' || $sapi !== 'lock' || $component === null || $supportedBranches !== [] || $extensions !== [] || $apiExposure !== []) {
                throw new InvalidArgumentException('Composer evidence requires a lock-context package identity.');
            }
        } elseif ($context === 'lock'
            || ($context === 'cli' && ! in_array($sapi, ['cli', 'phpdbg'], true))
            || ($context === 'web' && ! in_array($sapi, ['fpm-fcgi', 'apache2handler', 'cgi-fcgi', 'litespeed'], true))
        ) {
            throw new InvalidArgumentException('Runtime SAPI and observation context are inconsistent.');
        }

        if ($kind === 'php' && (($component !== null && $component !== 'php') || ($phpVersion !== null && $phpVersion !== $version))) {
            throw new InvalidArgumentException('PHP observation identity is contradictory.');
        }

        if ($kind === 'extension' && $extensionInventoryComplete && $component !== null && ! array_key_exists($component, $extensions)) {
            throw new InvalidArgumentException('Complete extension inventory contradicts the observed component.');
        }

        if ($observationVerified && $observationSource === null) {
            throw new InvalidArgumentException('Verified runtime evidence requires a source identifier.');
        }

        foreach ($supportedBranches as $branch) {
            if (! is_string($branch) || ! Advisory::validBranch($branch)) {
                throw new InvalidArgumentException('Malformed supported PHP branch.');
            }
        }

        if (count(array_unique($supportedBranches)) !== count($supportedBranches)) {
            throw new InvalidArgumentException('Duplicate supported PHP branch.');
        }

        foreach ($extensions as $name => $extensionVersion) {
            if (preg_match('/\A[a-z0-9_.-]+\z/', $name) !== 1 || ! Advisory::validVersion($extensionVersion)) {
                throw new InvalidArgumentException('Malformed loaded extension evidence.');
            }
        }

        foreach ($apiExposure as $api => $exposed) {
            if (preg_match('/\A[a-z0-9_.-]+\z/', $api) !== 1 || ! is_bool($exposed)) {
                throw new InvalidArgumentException('Malformed API exposure evidence.');
            }
        }
    }

    private static function validDate(string $date): bool
    {
        if (preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $date) !== 1) {
            return false;
        }

        [$year, $month, $day] = array_map('intval', explode('-', $date));

        return checkdate($month, $day, $year);
    }
}
