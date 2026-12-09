<?php

use PHPUnit\Framework\TestCase;

final class EvolvePhp2RuntimeHardeningDocumentationTest extends TestCase
{
    public function testRequirementsSeparateLanguageCompatibilityFromRuntimeSecurity(): void
    {
        $section = $this->section($this->read('website/docs/next/getting-started/requirements.md'), 'Runtime security requirements');

        self::assertStringContainsString('PHP 8.4 is a minimum language compatibility baseline, not a security-supported patch level.', $section);
        self::assertStringContainsString('Track upstream PHP security advisories and supported release branches', $section);
        self::assertStringContainsString('A version string alone does not prove that the installed binary includes a security fix.', $section);
        self::assertStringContainsString('vendor security backports require distribution-specific evidence', $section);
        self::assertStringContainsString('Composer platform checks do not verify interpreter or native-library patch status.', $section);
    }

    public function testRequirementsCoverDeploymentSurfacesAndIsolation(): void
    {
        $section = $this->section($this->read('website/docs/next/getting-started/requirements.md'), 'Runtime security requirements');

        self::assertMatchesRegularExpression('/PHP CLI.*PHP-FPM.*Apache module.*other deployment SAPIs/s', $section);
        self::assertMatchesRegularExpression('/required and optional extensions.*bundled native libraries/s', $section);
        self::assertMatchesRegularExpression('/production INI.*error disclosure.*session security.*extension minimization/s', $section);
        self::assertMatchesRegularExpression('/persistent workers.*request-state cleanup.*process recycling/s', $section);
        self::assertMatchesRegularExpression('/container image provenance.*supported base images.*digest pinning.*vulnerability assessment.*least privilege.*rebuild/s', $section);
        self::assertMatchesRegularExpression('/legacy PHP 7\.4 client.*isolated.*EvolvePHP 2 Core/s', $section);
    }

    public function testDevelopmentPolicyRequiresEvidenceAndClassifiesOwnership(): void
    {
        $section = $this->section($this->read('DEVELOPMENT.md'), 'Runtime Security Verification');

        self::assertMatchesRegularExpression('/upstream interpreter vulnerabilities.*vendor distribution and bundled-library vulnerabilities.*EvolvePHP-owned security defects.*operator-controlled deployment risks.*unverified or conditional security exposure/s', $section);
        self::assertStringContainsString('Record the exact executable path, SAPI, build and distribution provenance', $section);
        self::assertStringContainsString('Do not infer patch status from a version string alone; require evidence for vendor backports.', $section);
        self::assertMatchesRegularExpression('/CLI.*PHP-FPM.*Apache module.*other deployed SAPIs/s', $section);
        self::assertMatchesRegularExpression('/extensions.*native libraries.*container image.*digest/s', $section);
        self::assertStringContainsString('An unavailable external scanner or an unrelated upstream defect is not an unconditional framework-development blocker.', $section);
    }

    public function testDevelopmentPolicyKeepsValidationAndSecurityBoundaries(): void
    {
        $section = $this->section($this->read('DEVELOPMENT.md'), 'Runtime Security Verification');

        self::assertMatchesRegularExpression('/production INI.*error disclosure.*session security.*extension minimization/s', $section);
        self::assertMatchesRegularExpression('/persistent workers.*request-state cleanup.*process recycling/s', $section);
        self::assertStringContainsString('Report unavailable or unassured runtime checks as NOT RUN', $section);
        self::assertStringContainsString('The legacy PHP 7.4 client is isolated from EvolvePHP 2 Core runtime requirements.', $section);
        self::assertStringContainsString('These checks do not make EvolvePHP a guarantor of runtime security.', $section);
    }

    private function read(string $path): string
    {
        $fullPath = dirname(__DIR__, 2) . '/' . $path;
        self::assertFileExists($fullPath);
        $content = file_get_contents($fullPath);
        self::assertIsString($content);

        return $content;
    }

    private function section(string $document, string $heading): string
    {
        $matched = preg_match('/^## ' . preg_quote($heading, '/') . '\R(.*?)(?=^## |\z)/ms', $document, $matches);
        self::assertSame(1, $matched, 'Missing section: ' . $heading);

        return $matches[1];
    }
}
