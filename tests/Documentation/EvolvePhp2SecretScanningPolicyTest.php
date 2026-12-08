<?php

use PHPUnit\Framework\TestCase;

final class EvolvePhp2SecretScanningPolicyTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = dirname(__DIR__, 2);
    }

    public function testWorkflowHasBoundedReadOnlyTriggersAndPinnedCheckout(): void
    {
        $workflow = $this->read('.github/workflows/security.yml');

        self::assertMatchesRegularExpression('/^  pull_request:\R    branches:\R      - 2\.x$/m', $workflow);
        self::assertMatchesRegularExpression('/^  push:\R    branches:\R      - 2\.x$/m', $workflow);
        self::assertMatchesRegularExpression('/^  schedule:\R    - cron: .+$/m', $workflow);
        self::assertStringContainsString('workflow_dispatch:', $workflow);
        self::assertStringContainsString("github.ref == 'refs/heads/2.x'", $workflow);
        self::assertMatchesRegularExpression('/^permissions:\R  contents: read$/m', $workflow);
        self::assertStringContainsString('runs-on: ubuntu-24.04', $workflow);
        self::assertStringContainsString('timeout-minutes: 5', $workflow);
        self::assertStringContainsString('actions/checkout@3d3c42e5aac5ba805825da76410c181273ba90b1', $workflow);
        self::assertStringContainsString('fetch-depth: 0', $workflow);
        self::assertStringContainsString('persist-credentials: false', $workflow);
        self::assertStringNotContainsString('pull_request_target:', $workflow);
        self::assertStringNotContainsString('upload-artifact', $workflow);
        self::assertStringNotContainsString('security-events: write', $workflow);
    }

    public function testScannerIntegrityCoverageAndQuietFailureAreExplicit(): void
    {
        $workflow = $this->read('.github/workflows/security.yml');
        $runner = $this->read('tools/security/scan-secrets.sh');
        $tests = $this->read('tools/security/test-secret-scan.sh');
        $hash = '551f6fc83ea457d62a0d98237cbad105af8d557003051f41f3e7ca7b3f2470eb';

        self::assertStringContainsString('gitleaks_8.30.1_linux_x64.tar.gz', $workflow);
        self::assertStringContainsString($hash, $workflow);
        self::assertStringContainsString('sha256sum --check --status', $workflow);
        self::assertStringContainsString($hash, $runner);
        self::assertStringContainsString('sha256sum --', $runner);
        self::assertStringContainsString('version', $runner);
        self::assertStringContainsString('8.30.1', $runner);
        self::assertStringContainsString('--log-opts=', $runner);
        self::assertStringContainsString('--diff-merges=first-parent', $runner);
        self::assertStringContainsString('merge-base', $runner);
        self::assertStringContainsString('rev-parse --is-shallow-repository', $runner);
        self::assertStringContainsString('ls-tree -rz --full-tree', $runner);
        self::assertStringContainsString('cat-file blob', $runner);
        self::assertStringContainsString('hash-object --no-filters', $runner);
        self::assertStringContainsString('cmp -s "$tmp/manifest-sorted" "$tmp/snapshot-sorted"', $runner);
        self::assertStringContainsString('--ignore-gitleaks-allow', $runner);
        self::assertStringContainsString('--gitleaks-ignore-path', $runner);
        self::assertStringContainsString('--config', $runner);
        self::assertStringContainsString('--redact=100', $runner);
        self::assertStringContainsString('status=execution-error', $runner);
        self::assertStringContainsString('status=timeout', $runner);
        self::assertStringContainsString('status=incomplete', $runner);
        self::assertStringContainsString('unsupported-binary-history status=incomplete', $runner);
        self::assertStringContainsString('unsupported-binary-snapshot status=incomplete', $runner);
        $authorized = 'DEVELOPMENT.md|website/docs/next/packages/redis.md|.github/workflows/redis-compatibility.yml|tests/Documentation/EvolvePhp2RedisCompatibilitySecurityPolicyTest.php|tools/security/scan-secrets.sh|tools/security/test-secret-scan.sh|tests/Documentation/EvolvePhp2SecretScanningPolicyTest.php';
        self::assertStringContainsString($authorized, $runner);
        self::assertStringContainsString('for path in DEVELOPMENT.md website/docs/next/packages/redis.md .github/workflows/redis-compatibility.yml tests/Documentation/EvolvePhp2RedisCompatibilitySecurityPolicyTest.php tools/security/scan-secrets.sh tools/security/test-secret-scan.sh tests/Documentation/EvolvePhp2SecretScanningPolicyTest.php; do', $runner);
        self::assertStringNotContainsString('.github/workflows/security.yml|tools/security/scan-secrets.sh', $runner);
        self::assertStringContainsString('introduced-then-removed', $tests);
        self::assertStringContainsString('merge-resolution-introduction', $tests);
        self::assertStringContainsString('invalid-artifact-checksum', $tests);
        self::assertStringContainsString('export-ignored-tracked-blob', $tests);
        self::assertStringContainsString('large-tracked-symlink', $tests);
        self::assertStringContainsString('missing-tracked-blob', $tests);
        self::assertStringContainsString('unsupported-tracked-entry', $tests);
        self::assertStringContainsString('unexpected-candidate-path', $tests);
        self::assertStringContainsString('unexpected-security-workflow', $tests);
        self::assertStringContainsString('authorized-seven-path-overlay', $tests);
        self::assertStringContainsString('unreviewed-binary-documentation', $tests);
        self::assertStringContainsString('text-finding-with-binary-history', $tests);
        self::assertStringContainsString('unreviewed-binary-candidate', $tests);
        self::assertStringContainsString('unreviewed-signature-binary-candidate', $tests);
        self::assertStringNotContainsString('--baseline-path', $runner);
    }

    public function testSyntheticContractRunsBeforeEveryRepositoryScanWithoutSuppression(): void
    {
        $workflow = $this->read('.github/workflows/security.yml');
        $fixture = strpos($workflow, 'bash tools/security/test-secret-scan.sh "$RUNNER_TEMP/gitleaks.tar.gz"');
        self::assertNotFalse($fixture);

        foreach (['--mode pr', '--mode protected', '--mode scheduled'] as $scan) {
            $position = strpos($workflow, $scan);
            self::assertNotFalse($position);
            self::assertLessThan($position, $fixture);
        }

        self::assertStringNotContainsString('continue-on-error', $workflow);
        self::assertStringNotContainsString('|| true', $workflow);
    }

    public function testDevelopmentGuideExplainsScannerBoundariesAndPrivateTriage(): void
    {
        $guide = $this->read('DEVELOPMENT.md');

        foreach ([
            '## Secret Scanning',
            'Gitleaks 8.30.1',
            'MIT',
            '551f6fc83ea457d62a0d98237cbad105af8d557003051f41f3e7ca7b3f2470eb',
            'tools/security/scan-secrets.sh',
            'tools/security/test-secret-scan.sh',
            'protected',
            'scheduled',
            'false positive',
            '120 seconds',
        ] as $required) {
            self::assertStringContainsString($required, $guide);
        }
    }

    private function read(string $path): string
    {
        $content = file_get_contents($this->root . '/' . $path);
        self::assertIsString($content);

        return $content;
    }
}
