<?php

declare(strict_types=1);

namespace Evolve\Core\Tests\Unit\Doctor\Security;

use Evolve\Core\Doctor\DoctorFinding;
use Evolve\Core\Doctor\DoctorReport;
use Evolve\Core\Doctor\DoctorRunner;
use Evolve\Core\Doctor\DoctorStatus;
use Evolve\Core\Doctor\Security\Advisory;
use Evolve\Core\Doctor\Security\AdvisoryCheck;
use Evolve\Core\Doctor\Security\Classification;
use Evolve\Core\Doctor\Security\Evidence;
use Evolve\Core\Doctor\Security\ReportJson;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SecurityAdvisoryCheckTest extends TestCase
{
    public function testMachineReportIsDeterministicAndSecretSafe(): void
    {
        $secret = 'token=do-not-print';
        $check = $this->check($this->advisory('php', 'php', '8.4.4'), new Evidence('php', '8.4.3', 'cli', ['8.4'], buildIdentity: $secret, deployment: $secret));
        $report = (new DoctorRunner([$check]))->run();
        $json = ReportJson::encode($report);

        self::assertSame($json, ReportJson::encode($report));
        self::assertStringNotContainsString($secret, $json);
        $decoded = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('bounded', $decoded['security_assessment']);
        self::assertFalse($decoded['security_certified']);
        self::assertSame('vendor-bulletin-1', $decoded['findings'][0]['advisory']['source']);
        self::assertSame('2026-12-01', $decoded['findings'][0]['advisory']['date']);
        self::assertSame('high', $decoded['findings'][0]['advisory']['severity']);
        self::assertSame('confirmed', $decoded['findings'][0]['advisory']['confidence']);
        self::assertSame('cli', $decoded['findings'][0]['target']);
        self::assertSame('caller-supplied', $decoded['findings'][0]['evidence']['source']);
        self::assertSame(['schema_version' => 1, 'successful' => false, 'security_assessment' => 'bounded', 'security_certified' => false, 'findings' => [[
            'identifier' => 'security.adv-1.cli',
            'status' => 'fail',
            'classification' => 'vulnerable',
            'message' => 'Observed component version precedes the applicable fix.',
            'remediation' => 'Apply security fix 8.4.4 and review the supplied advisory guidance.',
            'target' => 'cli',
            'component' => 'php',
            'advisory' => ['source' => 'vendor-bulletin-1', 'date' => '2026-12-01', 'severity' => 'high', 'confidence' => 'confirmed'],
            'evidence' => ['source' => 'caller-supplied', 'verified' => false, 'context' => 'cli', 'sapi' => 'cli', 'observation_date' => null, 'component' => 'php', 'observed_version' => '8.4.3', 'php_version' => '8.4.3', 'extension_inventory_complete' => false, 'scope' => 'runtime', 'installed_assessed' => false, 'backport_verified' => false, 'backport_reference' => null],
        ]]], $decoded);
    }

    public function testMachineReportRejectsUnclassifiedFindings(): void
    {
        $this->expectException(InvalidArgumentException::class);
        ReportJson::encode(new DoctorReport([new DoctorFinding('runtime.php.version', DoctorStatus::Pass, 'PHP is compatible.')]));
    }

    public function testEmptyAndUncertainSecurityReportsRemainAmbiguous(): void
    {
        $empty = json_decode(ReportJson::encode(new DoctorReport()), true, flags: JSON_THROW_ON_ERROR);
        self::assertTrue($empty['successful']);
        self::assertSame('incomplete', $empty['security_assessment']);
        self::assertFalse($empty['security_certified']);

        $unknown = (new DoctorRunner([new AdvisoryCheck('ADV-1', [], new Evidence('php', '8.4.3', 'cli', ['8.4']), '2026-12-12')]))->run();
        $decoded = json_decode(ReportJson::encode($unknown), true, flags: JSON_THROW_ON_ERROR);
        self::assertTrue($decoded['successful']);
        self::assertSame('incomplete', $decoded['security_assessment']);

        $conditionalAdvisory = $this->advisory('extension', 'curl', '8.4.4', extension: 'curl', api: 'curl.exec');
        $conditionalEvidence = new Evidence('php', '8.4.3', 'cli', ['8.4'], extensions: ['curl' => '8.4.3']);
        $conditional = json_decode(ReportJson::encode((new DoctorRunner([$this->check($conditionalAdvisory, $conditionalEvidence)]))->run()), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('incomplete', $conditional['security_assessment']);
        self::assertFalse($conditional['security_certified']);
    }

    /** @return iterable<string, array{string, string, Classification}> */
    public static function versionCases(): iterable
    {
        yield 'affected 8.4' => ['8.4.3', '8.4.4', Classification::Vulnerable];
        yield 'fixed 8.4' => ['8.4.4', '8.4.4', Classification::Patched];
        yield 'branch coverage gap' => ['8.5.1', '8.4.4', Classification::Unknown];
        yield 'affected 8.5' => ['8.5.1', '8.5.2', Classification::Vulnerable];
        yield 'fixed 8.5' => ['8.5.2', '8.5.2', Classification::Patched];
    }

    #[DataProvider('versionCases')]
    public function testBranchAwarePhpComparison(string $observed, string $fixed, Classification $expected): void
    {
        $finding = $this->check($this->advisory('php', 'php', $fixed), new Evidence('php', $observed, 'cli', ['8.4', '8.5']))->run();
        self::assertSame($expected, $finding->classification());
        self::assertSame(match ($expected) {
            Classification::Vulnerable => DoctorStatus::Fail,
            Classification::Unknown => DoctorStatus::Warning,
            default => DoctorStatus::Pass,
        }, $finding->status());
    }

    public function testVerifiedAndUnverifiedBackports(): void
    {
        $advisory = $this->advisory('php', 'php', '8.4.4');
        $unverified = new Evidence('php', '8.4.3', 'cli', ['8.4'], backportAdvisory: 'ADV-1');
        $verified = new Evidence('php', '8.4.3', 'cli', ['8.4'], backportAdvisory: 'ADV-1', backportSource: 'vendor-bulletin-1', backportVerified: true, buildIdentity: 'build-a', backportVersion: '8.4.3', backportBuildIdentity: 'build-a', backportVerificationReference: 'signed-vendor-note');
        self::assertSame(Classification::Unknown, $this->check($advisory, $unverified)->run()->classification());
        self::assertSame(Classification::Patched, $this->check($advisory, $verified)->run()->classification());
        $verifiedReport = json_decode(ReportJson::encode((new DoctorRunner([$this->check($advisory, $verified)]))->run()), true, flags: JSON_THROW_ON_ERROR);
        self::assertTrue($verifiedReport['findings'][0]['evidence']['backport_verified']);
        self::assertSame('signed-vendor-note', $verifiedReport['findings'][0]['evidence']['backport_reference']);
        self::assertSame(Classification::Unknown, $this->check($advisory, new Evidence('php', '8.4.3', 'cli', ['8.4'], backportAdvisory: 'ADV-1', backportSource: 'vendor-bulletin-1', backportVerified: true))->run()->classification());
        self::assertSame(Classification::Unknown, $this->check($advisory, new Evidence('php', '8.4.3', 'cli', ['8.4'], backportAdvisory: 'ADV-1', backportSource: 'vendor-bulletin-1', backportVerified: true, buildIdentity: 'build-a', backportVersion: '8.4.2', backportBuildIdentity: 'build-a', backportVerificationReference: 'signed-vendor-note'))->run()->classification());
        self::assertSame(Classification::Unknown, $this->check($advisory, new Evidence('php', '8.4.3', 'cli', ['8.4'], backportAdvisory: 'ADV-1', backportSource: 'vendor-bulletin-1', backportVerified: true, buildIdentity: 'build-a', backportVersion: '8.4.3', backportBuildIdentity: 'build-b', backportVerificationReference: 'signed-vendor-note'))->run()->classification());
    }

    public function testBlankBuildIdentityCannotVerifyBackport(): void
    {
        $advisory = $this->advisory('php', 'php', '8.4.4');
        foreach (['', ' ', "\t"] as $blank) {
            $evidence = new Evidence('php', '8.4.3', 'cli', ['8.4'], backportAdvisory: 'ADV-1', backportSource: 'vendor-bulletin-1', backportVerified: true, buildIdentity: $blank, backportVersion: '8.4.3', backportBuildIdentity: $blank, backportVerificationReference: 'signed-vendor-note');
            self::assertSame(Classification::Unknown, $this->check($advisory, $evidence)->run()->classification());
        }
    }

    public function testExplicitBranchCoverageAndUnaffectedBranches(): void
    {
        $advisory = new Advisory('ADV-1', 'php', 'php', '8.4.4', 'high', 'vendor-bulletin-1', '2026-12-01', 'confirmed', 'Apply update.', fixedVersionsByBranch: ['8.5' => '8.5.2'], unaffectedBranches: ['8.6']);
        self::assertSame(Classification::Vulnerable, $this->check($advisory, new Evidence('php', '8.5.1', 'cli', ['8.5']))->run()->classification());
        self::assertSame(Classification::Patched, $this->check($advisory, new Evidence('php', '8.5.2', 'cli', ['8.5']))->run()->classification());
        self::assertSame(Classification::NotApplicable, $this->check($advisory, new Evidence('php', '8.6.1', 'cli', ['8.6']))->run()->classification());
        self::assertSame(Classification::Unknown, $this->check($advisory, new Evidence('php', '8.7.1', 'cli', ['8.7']))->run()->classification());
    }

    public function testContradictoryAdvisoryBranchDeclarationIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Advisory('ADV-1', 'php', 'php', '8.4.4', 'high', 'vendor-bulletin-1', '2026-12-01', 'confirmed', 'Apply update.', unaffectedBranches: ['8.4']);
    }

    public function testMissingSupportMatrixIsUnknown(): void
    {
        self::assertSame(Classification::Unknown, $this->check($this->advisory('php', 'php', '8.4.4'), new Evidence('php', '8.3.9', 'cli', []))->run()->classification());
    }

    public function testUnsupportedRuntimeAndMissingExtension(): void
    {
        self::assertSame(Classification::EndOfLife, $this->check($this->advisory('php', 'php', '8.4.4'), new Evidence('php', '8.3.9', 'cli', ['8.4']))->run()->classification());
        self::assertSame(Classification::NotApplicable, $this->check($this->advisory('extension', 'curl', '8.4.4', extension: 'curl'), new Evidence('php', '8.4.3', 'cli', ['8.4'], extensionInventoryComplete: true))->run()->classification());
    }

    public function testIncompleteExtensionInventoryDoesNotEstablishAbsence(): void
    {
        $advisory = $this->advisory('extension', 'curl', '8.4.4', extension: 'curl');
        self::assertSame(Classification::Unknown, $this->check($advisory, new Evidence('php', '8.4.3', 'cli', ['8.4']))->run()->classification());
        $phpAdvisory = new Advisory('ADV-1', 'php', 'php', '8.4.4', 'high', 'vendor-bulletin-1', '2026-12-01', 'confirmed', 'Apply update.', extension: 'curl');
        self::assertSame(Classification::Unknown, $this->check($phpAdvisory, new Evidence('php', '8.4.3', 'cli', ['8.4']))->run()->classification());
    }

    public function testPhpSupportAndExtensionVersionAreIndependent(): void
    {
        $advisory = $this->advisory('extension', 'curl', '2.3.4', extension: 'curl');
        $evidence = new Evidence('php', '8.4.3', 'cli', ['8.4'], extensions: ['curl' => '2.3.3']);
        self::assertSame(Classification::Vulnerable, $this->check($advisory, $evidence)->run()->classification());
        $unsupported = new Evidence('php', '8.3.9', 'cli', ['8.4'], extensions: ['curl' => '2.3.4']);
        self::assertSame(Classification::EndOfLife, $this->check($advisory, $unsupported)->run()->classification());
        $decoded = json_decode(ReportJson::encode((new DoctorRunner([$this->check($advisory, $evidence)]))->run()), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('curl', $decoded['findings'][0]['component']);
        self::assertSame('curl', $decoded['findings'][0]['evidence']['component']);
        self::assertSame('2.3.3', $decoded['findings'][0]['evidence']['observed_version']);
        self::assertSame('8.4.3', $decoded['findings'][0]['evidence']['php_version']);
    }

    public function testStandaloneExtensionObservationRequiresIndependentPhpVersion(): void
    {
        $advisory = $this->advisory('extension', 'curl', '2.3.4');
        $missingPhp = new Evidence('extension', '2.3.3', 'cli', ['8.4'], component: 'curl', extensions: ['curl' => '2.3.3']);
        self::assertSame(Classification::Unknown, $this->check($advisory, $missingPhp)->run()->classification());

        $supported = new Evidence('extension', '2.3.3', 'cli', ['8.4'], component: 'curl', extensions: ['curl' => '2.3.3'], phpVersion: '8.4.3');
        self::assertSame(Classification::Vulnerable, $this->check($advisory, $supported)->run()->classification());

        $unsupported = new Evidence('extension', '2.3.3', 'cli', ['8.4'], component: 'curl', extensions: ['curl' => '2.3.3'], phpVersion: '8.3.9');
        self::assertSame(Classification::EndOfLife, $this->check($advisory, $unsupported)->run()->classification());

        $contradictory = new Evidence('extension', '2.3.3', 'cli', ['8.4'], component: 'curl', extensions: ['curl' => '2.3.2'], phpVersion: '8.4.3');
        self::assertSame(Classification::Unknown, $this->check($advisory, $contradictory)->run()->classification());
    }

    public function testCompleteStandaloneExtensionInventoryCannotOmitObservedComponent(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Evidence('extension', '2.3.3', 'cli', ['8.4'], component: 'curl', extensionInventoryComplete: true, phpVersion: '8.4.3');
    }

    public function testIncompleteStandaloneExtensionInventoryDoesNotEstablishAbsence(): void
    {
        $advisory = $this->advisory('extension', 'curl', '2.3.4');
        $evidence = new Evidence('extension', '2.3.3', 'cli', ['8.4'], component: 'curl', phpVersion: '8.4.3');
        self::assertSame(Classification::Unknown, $this->check($advisory, $evidence)->run()->classification());
    }

    public function testLoadedExtensionWithUnknownApiExposureIsConditional(): void
    {
        $advisory = $this->advisory('extension', 'curl', '8.4.4', extension: 'curl', api: 'curl.exec');
        $evidence = new Evidence('php', '8.4.3', 'cli', ['8.4'], extensions: ['curl' => '8.4.3']);
        self::assertSame(Classification::ConditionalExposure, $this->check($advisory, $evidence)->run()->classification());
    }

    public function testCliEvidenceDoesNotCertifyWebAndIndependentWebEvidenceDoes(): void
    {
        $advisory = $this->advisory('php', 'php', '8.4.4');
        self::assertSame(Classification::Unknown, $this->check($advisory, new Evidence('php', '8.4.4', 'cli', ['8.4']), target: 'web')->run()->classification());
        self::assertSame(Classification::Unknown, $this->check($advisory, new Evidence('php', '8.4.3', 'fpm-fcgi', ['8.4'], context: 'web'), target: 'web')->run()->classification());
        self::assertSame(Classification::Vulnerable, $this->check($advisory, new Evidence('php', '8.4.3', 'fpm-fcgi', ['8.4'], context: 'web', observationSource: 'web-worker-inventory', observationVerified: true, observationDate: '2026-12-11'), target: 'web')->run()->classification());
    }

    public function testConflictingRuntimeContextIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Evidence('php', '8.4.4', 'cli', ['8.4'], context: 'web', observationSource: 'web-worker-inventory', observationVerified: true);
    }

    public function testCliContextWithWebSapiIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Evidence('php', '8.4.4', 'fpm-fcgi', ['8.4']);
    }

    public function testUnrecognizedWebSapiCannotClaimIndependentWebRuntime(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Evidence('php', '8.4.4', 'unrecognized-sapi', ['8.4'], context: 'web', observationSource: 'web-worker-inventory', observationVerified: true);
    }

    public function testExtensionEvidenceComponentMustMatchAdvisory(): void
    {
        $advisory = $this->advisory('extension', 'curl', '2.3.4');
        $evidence = new Evidence('extension', '8.4.4', 'cli', ['8.4'], component: 'openssl', extensions: ['curl' => '2.3.3']);
        self::assertSame(Classification::Unknown, $this->check($advisory, $evidence)->run()->classification());
    }

    public function testMachineReportKeepsMismatchedStandaloneExtensionIdentitySeparate(): void
    {
        $secret = 'token=do-not-print';
        $advisory = $this->advisory('extension', 'curl', '2.3.4');
        $evidence = new Evidence('extension', '8.4.4', 'cli', ['8.4'], component: 'openssl', extensions: ['curl' => '2.3.3'], buildIdentity: $secret, phpVersion: '8.4.3');
        $report = (new DoctorRunner([$this->check($advisory, $evidence)]))->run();
        $json = ReportJson::encode($report);
        $finding = json_decode($json, true, flags: JSON_THROW_ON_ERROR)['findings'][0];

        self::assertSame($json, ReportJson::encode($report));
        self::assertStringNotContainsString($secret, $json);
        self::assertSame('unknown', $finding['classification']);
        self::assertSame('curl', $finding['component']);
        self::assertSame('openssl', $finding['evidence']['component']);
        self::assertNull($finding['evidence']['observed_version']);
    }

    public function testMachineReportKeepsMismatchedComposerPackageIdentitySeparate(): void
    {
        $secret = 'token=do-not-print';
        $advisory = $this->advisory('composer', 'example/library', '2.1.4');
        $evidence = new Evidence('composer', '9.9.9', 'lock', [], context: 'lock', component: 'other/library', buildIdentity: $secret);
        $report = (new DoctorRunner([$this->check($advisory, $evidence, 'lock')]))->run();
        $json = ReportJson::encode($report);
        $finding = json_decode($json, true, flags: JSON_THROW_ON_ERROR)['findings'][0];

        self::assertSame($json, ReportJson::encode($report));
        self::assertStringNotContainsString($secret, $json);
        self::assertSame('unknown', $finding['classification']);
        self::assertSame('example/library', $finding['component']);
        self::assertSame('other/library', $finding['evidence']['component']);
        self::assertNull($finding['evidence']['observed_version']);
    }

    public function testMalformedApiExposureCannotProduceNonApplicability(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Evidence('php', '8.4.3', 'cli', ['8.4'], apiExposure: ['curl.exec' => 'false']);
    }

    public function testLockedComposerVersionsAndInstalledIdentity(): void
    {
        $advisory = $this->advisory('composer', 'example/library', '2.1.4');
        self::assertSame(Classification::Vulnerable, $this->check($advisory, new Evidence('composer', '2.1.3', 'lock', [], context: 'lock', component: 'example/library'), 'lock')->run()->classification());
        self::assertSame(Classification::Patched, $this->check($advisory, new Evidence('composer', '2.1.4', 'lock', [], context: 'lock', component: 'example/library'), 'lock')->run()->classification());
        self::assertSame(Classification::Unknown, $this->check($advisory, new Evidence('composer', '2.1.4', 'lock', [], context: 'lock', component: 'example/library', installedVersion: '2.1.3'), 'lock')->run()->classification());
    }

    public function testComposerAssessmentRequiresLockIdentityAndDoesNotCertifyInstallation(): void
    {
        $advisory = $this->advisory('composer', 'example/library', '2.1.4');
        $lock = new Evidence('composer', '2.1.4', 'lock', [], context: 'lock', component: 'example/library', installedVersion: '2.1.4');
        $decoded = json_decode(ReportJson::encode((new DoctorRunner([$this->check($advisory, $lock, 'lock')]))->run()), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('patched', $decoded['findings'][0]['classification']);
        self::assertSame('example/library', $decoded['findings'][0]['component']);
        self::assertSame('example/library', $decoded['findings'][0]['evidence']['component']);
        self::assertSame('2.1.4', $decoded['findings'][0]['evidence']['observed_version']);
        self::assertSame('locked_dependency', $decoded['findings'][0]['evidence']['scope']);
        self::assertFalse($decoded['findings'][0]['evidence']['installed_assessed']);
    }

    public function testComposerLockCannotEstablishRuntimeSapiOrApiNonApplicability(): void
    {
        $sapiAdvisory = new Advisory('ADV-1', 'composer', 'example/library', '2.1.4', 'high', 'vendor-bulletin-1', '2026-12-01', 'confirmed', 'Apply update.', sapi: 'fpm-fcgi');
        $extensionAdvisory = new Advisory('ADV-1', 'composer', 'example/library', '2.1.4', 'high', 'vendor-bulletin-1', '2026-12-01', 'confirmed', 'Apply update.', extension: 'curl');
        $apiAdvisory = new Advisory('ADV-1', 'composer', 'example/library', '2.1.4', 'high', 'vendor-bulletin-1', '2026-12-01', 'confirmed', 'Apply update.', api: 'library.use');
        $lock = new Evidence('composer', '2.1.3', 'lock', [], context: 'lock', component: 'example/library');
        self::assertSame(Classification::Unknown, $this->check($sapiAdvisory, $lock, 'lock')->run()->classification());
        self::assertSame(Classification::Unknown, $this->check($extensionAdvisory, new Evidence('composer', '2.1.3', 'lock', [], context: 'lock', component: 'example/library', extensionInventoryComplete: true), 'lock')->run()->classification());
        self::assertSame(Classification::ConditionalExposure, $this->check($apiAdvisory, $lock, 'lock')->run()->classification());
    }

    public function testPhpObservationRejectsContradictoryComponent(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Evidence('php', '8.4.3', 'cli', ['8.4'], component: 'curl');
    }

    public function testPhpObservationRejectsContradictoryVersion(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Evidence('php', '8.4.3', 'cli', ['8.4'], component: 'php', phpVersion: '8.4.4');
    }

    public function testContradictoryPhpAdvisoryIsUnknownBeforeLifecycleClassification(): void
    {
        $advisory = $this->advisory('php', 'curl', '8.4.4');
        $evidence = new Evidence('php', '8.3.9', 'cli', ['8.4']);
        self::assertSame(Classification::Unknown, $this->check($advisory, $evidence)->run()->classification());
    }

    public function testVerifiedWebObservationRequiresCurrentDate(): void
    {
        $advisory = $this->advisory('php', 'php', '8.4.4');
        foreach ([null, '2026-01-01', '2026-12-13'] as $date) {
            $evidence = new Evidence('php', '8.4.4', 'fpm-fcgi', ['8.4'], context: 'web', observationSource: 'web-worker-inventory', observationVerified: true, observationDate: $date);
            self::assertSame(Classification::Unknown, $this->check($advisory, $evidence, 'web')->run()->classification());
        }
        $current = new Evidence('php', '8.4.4', 'fpm-fcgi', ['8.4'], context: 'web', observationSource: 'web-worker-inventory', observationVerified: true, observationDate: '2026-12-11');
        self::assertSame(Classification::Patched, $this->check($advisory, $current, 'web')->run()->classification());
        $decoded = json_decode(ReportJson::encode((new DoctorRunner([$this->check($advisory, $current, 'web')]))->run()), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('php', $decoded['findings'][0]['component']);
        self::assertSame('8.4.4', $decoded['findings'][0]['evidence']['observed_version']);
        self::assertSame('2026-12-11', $decoded['findings'][0]['evidence']['observation_date']);
        self::assertSame('web-worker-inventory', $decoded['findings'][0]['evidence']['source']);
    }

    public function testComposerKindCannotMasqueradeAsCliRuntime(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Evidence('composer', '2.1.4', 'cli', [], component: 'example/library');
    }

    public function testMissingStaleAndContradictoryEvidenceAreUnknown(): void
    {
        $evidence = new Evidence('php', '8.4.3', 'cli', ['8.4']);
        self::assertSame(Classification::Unknown, (new AdvisoryCheck('ADV-1', [], $evidence, '2026-12-12'))->run()->classification());
        self::assertSame(Classification::Unknown, $this->check($this->advisory('php', 'php', '8.4.4', '2026-01-01'), $evidence)->run()->classification());
        self::assertSame(Classification::Unknown, (new AdvisoryCheck('ADV-1', [$this->advisory('php', 'php', '8.4.4'), $this->advisory('php', 'php', '8.4.5')], $evidence, '2026-12-12'))->run()->classification());
    }

    public function testMalformedAdvisoryInputIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->advisory('composer', 'example/library', 'not-a-version');
    }

    public function testLimitedConfidenceCannotEstablishCleanOrVulnerableClassification(): void
    {
        $advisory = new Advisory('ADV-1', 'php', 'php', '8.4.4', 'high', 'vendor-bulletin-1', '2026-12-01', 'limited', 'Review the advisory.');
        self::assertSame(Classification::Unknown, $this->check($advisory, new Evidence('php', '8.4.4', 'cli', ['8.4']))->run()->classification());
    }

    public function testRemediationAndMachineOutputDoNotExposeSuppliedSecrets(): void
    {
        $secret = 'token=do-not-print';
        $advisory = $this->advisory('php', 'php', '8.4.4');
        $finding = $this->check($advisory, new Evidence('php', '8.4.3', 'cli', ['8.4'], buildIdentity: $secret, deployment: $secret))->run();
        self::assertSame(Classification::Vulnerable, $finding->classification());
        self::assertStringNotContainsString($secret, $finding->message() . $finding->remediation());
        self::assertStringContainsString('8.4.4', (string) $finding->remediation());
        self::assertSame('security.adv-1.cli', $finding->identifier());
        self::assertSame($finding->identifier(), (new DoctorRunner([$this->check($advisory, new Evidence('php', '8.4.3', 'cli', ['8.4']))]))->run()->findings()[0]->identifier());
    }

    private function check(?Advisory $advisory, Evidence $evidence, string $target = 'cli'): AdvisoryCheck
    {
        return new AdvisoryCheck('ADV-1', $advisory === null ? [] : [$advisory], $evidence, '2026-12-12', target: $target);
    }

    private function advisory(string $kind, string $component, string $fixed, string $date = '2026-12-01', ?string $extension = null, ?string $api = null): Advisory
    {
        return new Advisory('ADV-1', $kind, $component, $fixed, 'high', 'vendor-bulletin-1', $date, 'confirmed', 'Apply the documented security update.', $extension, null, $api);
    }
}
