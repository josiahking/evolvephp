<?php

use PHPUnit\Framework\TestCase;

final class EvolvePhp2SecurityResponsePolicyTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = dirname(__DIR__, 2);
    }

    public function testPrivateIntakePreservesEmailFallbackAndSafeEvidence(): void
    {
        $policy = $this->read('SECURITY.md');

        self::assertMatchesRegularExpression('/report suspected vulnerabilities privately.*josiahaccounts@gmail\.com/is', $policy);
        self::assertMatchesRegularExpression('/affected.*versions?.*PHP.*runtime.*steps to reproduce/is', $policy);
        self::assertMatchesRegularExpression('/logs.*secrets.*removed|sanitized.*evidence/is', $policy);
        self::assertMatchesRegularExpression('/do not.*public GitHub issues.*public discussions.*public pull requests/is', $policy);
    }

    public function testGithubPrivateReportingIsConditionalAndNoSlaIsPromised(): void
    {
        $policy = $this->read('SECURITY.md');

        self::assertMatchesRegularExpression('/prefer GitHub private vulnerability reporting when available.*if.*unavailable.*maintainer email/is', $policy);
        self::assertMatchesRegularExpression('/no guaranteed response time.*no guaranteed remediation time.*no service-level agreement/is', $policy);
        self::assertDoesNotMatchRegularExpression('/activation has not been verified|GitHub private vulnerability reporting is (?:enabled|always available)|GitHub private vulnerability reporting will always be available|guaranteed (?:response|remediation) within/i', $policy);
    }

    public function testConfidentialTriageUsesEvidenceAndKeepsDisclosureCoordinated(): void
    {
        $policy = $this->read('SECURITY.md');

        self::assertMatchesRegularExpression('/suspected vulnerabilities confidentially.*restrict access.*evidence/is', $policy);
        self::assertMatchesRegularExpression('/severity.*reachability.*impact.*evidence/is', $policy);
        self::assertMatchesRegularExpression('/affected and fixed versions.*verified.*coordinated disclosure/is', $policy);
        self::assertDoesNotMatchRegularExpression('/publish.*exploit details.*before.*fix/i', $policy);
    }

    public function testSupportAndRuntimeResponsibilitiesAreExplicit(): void
    {
        $policy = $this->read('SECURITY.md');

        self::assertMatchesRegularExpression('/EvolvePHP 1.*legacy.*may be considered/is', $policy);
        self::assertMatchesRegularExpression('/EvolvePHP 2.*under development.*not production.ready/is', $policy);
        self::assertMatchesRegularExpression('/framework.*upstream dependenc(?:y|ies).*PHP runtime.*application.*operator/is', $policy);
        self::assertMatchesRegularExpression('/Composer.*does not.*patched.*PHP runtime/is', $policy);
        self::assertDoesNotMatchRegularExpression('/EvolvePHP 2.*production supported|all PHP versions are supported/is', $policy);
    }

    public function testDevelopmentGuidanceRequiresRegressionAndNormalGates(): void
    {
        $guide = $this->section($this->read('DEVELOPMENT.md'), 'Security Response');

        self::assertMatchesRegularExpression('/SECURITY\.md.*private.*confidential.*evidence/is', $guide);
        self::assertMatchesRegularExpression('/minimal.*independently reviewable.*patch/is', $guide);
        self::assertMatchesRegularExpression('/synthetic regression tests.*positive.*negative.*denial.*failure/is', $guide);
        self::assertMatchesRegularExpression('/confirmed implementation defects.*RED to GREEN.*fails before.*passes after/is', $guide);
        self::assertMatchesRegularExpression('/review.*validation.*Git.*release authorization/is', $guide);
        self::assertMatchesRegularExpression('/no automatic emergency.*bypass/i', $guide);
    }

    public function testDevelopmentGuidancePreservesReleaseAndDisclosureBoundaries(): void
    {
        $guide = $this->section($this->read('DEVELOPMENT.md'), 'Security Response');

        self::assertMatchesRegularExpression('/supported release line.*backports require separate authorization and tests/is', $guide);
        self::assertMatchesRegularExpression('/published versions.*immutable.*coordinate disclosure/is', $guide);
        foreach (['SECURITY.md', 'RFC 0003', 'RFC 0008'] as $reference) {
            self::assertStringContainsString($reference, $guide);
        }
        self::assertDoesNotMatchRegularExpression('/(?:automatic|blanket) (?:emergency )?(?:gate )?bypass (?:is|has been) (?:granted|allowed)/i', $guide);
    }

    private function read(string $path): string
    {
        $fullPath = $this->root . DIRECTORY_SEPARATOR . $path;
        self::assertFileExists($fullPath);
        $content = file_get_contents($fullPath);
        self::assertIsString($content);

        return $content;
    }

    private function section(string $document, string $heading): string
    {
        $matched = preg_match('/^## ' . preg_quote($heading, '/') . '\\R(.*?)(?=^## |\\z)/ms', $document, $matches);
        self::assertSame(1, $matched, 'Missing section: ' . $heading);

        return $matches[1];
    }
}
