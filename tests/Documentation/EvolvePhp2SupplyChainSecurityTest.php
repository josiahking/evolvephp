<?php

use PHPUnit\Framework\TestCase;

final class EvolvePhp2SupplyChainSecurityTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = dirname(__DIR__, 2);
    }

    public function testDependabotConfigurationDeclaresRepositoryOwnedVersionUpdates(): void
    {
        $content = $this->readProjectFile('.github/dependabot.yml');

        $this->assertMatchesPattern('/^version:\s*2\s*$/m', $content);
        $this->assertMatchesPattern('/package-ecosystem:\s*"composer"|package-ecosystem:\s*composer/', $content);
        $this->assertMatchesPattern('/directory:\s*"\/"|directory:\s*\//', $content);
        $this->assertMatchesPattern('/package-ecosystem:\s*"github-actions"|package-ecosystem:\s*github-actions/', $content);
        $this->assertMatchesPattern('/directory:\s*"\/"|directory:\s*\/\s*$/m', $content);
        $this->assertMatchesPattern('/package-ecosystem:\s*"pip"|package-ecosystem:\s*pip/', $content);
        $this->assertMatchesPattern('/directory:\s*"\/website"|directory:\s*\/website/', $content);
        $this->assertSame(3, preg_match_all('/interval:\s*"weekly"|interval:\s*weekly/', $content, $matches));

        foreach ([
            '/registr(?:y|ies):/i',
            '/token|password|secret/i',
            '/auto.?merge/i',
            '/target-branch:/i',
        ] as $pattern) {
            $this->assertDoesNotMatchPattern($pattern, $content);
        }

        foreach ($this->evolvePathPackages() as $package) {
            $this->assertMatchesPattern('/"' . preg_quote($package, '/') . '"|\b' . preg_quote($package, '/') . '\b/', $content);
        }
    }

    public function testWorkspaceComposerDeclaresCanonicalSupplyChainScripts(): void
    {
        $manifest = $this->readJsonFile('composer.json');

        $this->assertArrayHasKey('scripts', $manifest);
        $this->assertArrayHasKey('security:audit', $manifest['scripts']);
        $this->assertArrayHasKey('licenses:check', $manifest['scripts']);
        $this->assertArrayHasKey('supply-chain', $manifest['scripts']);
        $this->assertSame('@composer audit --locked --abandoned=fail', $manifest['scripts']['security:audit']);
        $this->assertSame('@php tools/check-licenses.php', $manifest['scripts']['licenses:check']);
        $this->assertSame(['@security:audit', '@licenses:check'], $manifest['scripts']['supply-chain']);
        $this->assertSame(['@architecture', '@analyse', '@style:check', '@test'], $manifest['scripts']['quality']);
    }

    public function testBenchmarkAbandonmentExceptionIsNarrowAndGuardedBeforeInstall(): void
    {
        $manifest = $this->readJsonFile('benchmarks/composer.json');
        $ignored = $manifest['config']['policy']['abandoned']['ignore'] ?? [];
        $this->assertSame([], $ignored, 'The committed benchmark manifest must remain strict.');
        $this->assertSame('fail', $manifest['config']['policy']['abandoned']['audit']);
        $this->assertArrayNotHasKey('advisories', $manifest['config']['policy']);
        $this->assertArrayNotHasKey('malware', $manifest['config']['policy']);

        $job = $this->extractJob($this->readProjectFile('.github/workflows/quality.yml'), 'benchmark-policy');
        $this->assertStringContainsString('PH11-9-7-BENCH-DOCTRINE-20261210', $job);
        $this->assertStringContainsString('2027-03-10', $job);
        $this->assertStringContainsString('expires at a dedicated PHPBench modernization review or 2027-03-10 UTC, whichever occurs first', $job);
        $this->assertStringNotContainsString('expires at Phase 11.9.9 acceptance', $job);
        $this->assertStringContainsString('phpbench/phpbench', $job);
        $this->assertStringContainsString('doctrine/annotations', $job);
        $this->assertStringContainsString('composer audit --working-dir=benchmarks --locked --abandoned=fail', $job);
        $this->assertStringContainsString('$manifest["config"]["policy"]["abandoned"]["ignore"] = $expected;', $job);
        $this->assertBefore('composer audit --working-dir=benchmarks --locked', 'composer audit --working-dir="$audit_dir" --locked', $job);
        $this->assertBefore('PH11-9-7-BENCH-DOCTRINE-20261210', 'composer install --working-dir=benchmarks', $job);
    }

    public function testBenchmarkExceptionDocumentationUsesTheApprovedExpiry(): void
    {
        foreach (['DEVELOPMENT.md', 'benchmarks/README.md'] as $path) {
            $content = $this->readProjectFile($path);
            $this->assertStringContainsString('expires at the earlier of a dedicated PHPBench modernization review or March 10, 2027 (UTC hard cutoff)', $content, $path);
            $this->assertStringContainsString('Remove the exception sooner when PHPBench no longer requires Doctrine Annotations', $content, $path);
            $this->assertStringContainsString('Expiry does not automatically authorize renewal', $content, $path);
            $this->assertStringNotContainsString('Phase 11.9.9 acceptance', $content, $path);
        }
    }

    public function testBenchmarkAuditDispositionRejectsUnexpectedFindings(): void
    {
        $blocks = $this->benchmarkAuditPhpBlocks();
        $this->assertCount(4, $blocks);
        $base = ['advisories' => [], 'abandoned' => ['doctrine/annotations' => null], 'filter' => [], 'cooldown' => []];
        $this->assertSame(0, $this->runBenchmarkAuditPhp($blocks[1], $base, '1'));
        foreach ([
            'other abandoned' => ['abandoned' => ['doctrine/annotations' => null, 'other/abandoned' => null]],
            'Doctrine advisory' => ['advisories' => ['doctrine/annotations' => ['CVE-TEST' => []]]],
            'other advisory' => ['advisories' => ['other/package' => ['CVE-TEST' => []]]],
            'malware or other policy' => ['filter' => ['other/package' => ['malware' => true]]],
            'cooldown policy' => ['cooldown' => ['other/package' => []]],
            'unexpected field' => ['unexpected' => []],
        ] as $name => $change) {
            $this->assertSame(1, $this->runBenchmarkAuditPhp($blocks[1], array_replace($base, $change), '1'), $name);
        }
        $this->assertSame(1, $this->runBenchmarkAuditPhp($blocks[1], $base, '0'), 'unfiltered RC0 must fail');
        $this->assertNotSame(0, $this->runBenchmarkAuditPhp($blocks[1], '{malformed', '1'), 'malformed JSON must fail');
        $this->assertSame(0, $this->runBenchmarkAuditPhp($blocks[3], ['advisories' => [], 'abandoned' => [], 'filter' => [], 'cooldown' => []], null));
        $this->assertSame(1, $this->runBenchmarkAuditPhp($blocks[3], $base, null), 'disposition must contain no abandoned package');
    }

    public function testBenchmarkExceptionGuardRejectsVersionPathProductionAndExpiryChanges(): void
    {
        $guard = $this->benchmarkAuditPhpBlocks()[0];
        $manifest = $this->readJsonFile('benchmarks/composer.json');
        $lock = $this->readJsonFile('benchmarks/composer.lock');
        $this->assertSame(0, $this->runBenchmarkExceptionGuard($guard, $manifest, $lock));
        $unguarded = $manifest;
        $unguarded['config']['policy']['abandoned']['ignore'] = ['doctrine/annotations' => ['constraint' => '2.0.2']];
        $this->assertSame(1, $this->runBenchmarkExceptionGuard($guard, $unguarded, $lock));
        $wrongVersion = $lock;
        foreach ($wrongVersion['packages-dev'] as &$package) {
            if ($package['name'] === 'doctrine/annotations') {
                $package['version'] = '2.0.3';
            }
        }
        unset($package);
        $this->assertSame(1, $this->runBenchmarkExceptionGuard($guard, $manifest, $wrongVersion));
        $wrongPath = $lock;
        $wrongPath['packages-dev'][] = ['name' => 'other/owner', 'require' => ['doctrine/annotations' => '^2.0']];
        $this->assertSame(1, $this->runBenchmarkExceptionGuard($guard, $manifest, $wrongPath));
        $production = $lock;
        $production['packages'][] = ['name' => 'doctrine/annotations', 'version' => '2.0.2'];
        $this->assertSame(1, $this->runBenchmarkExceptionGuard($guard, $manifest, $production));
        $this->assertSame(1, $this->runBenchmarkExceptionGuard(str_replace('2027-03-10', '2000-01-01', $guard), $manifest, $lock));
    }

    /**
     * @param array<string, mixed> $manifest
     * @param array<string, mixed> $lock
     */
    private function runBenchmarkExceptionGuard(string $code, array $manifest, array $lock): int
    {
        $directory = $this->root . '/.evolve-benchmark-guard-' . bin2hex(random_bytes(6));
        mkdir($directory . '/benchmarks', 0700, true);
        file_put_contents($directory . '/benchmarks/composer.json', json_encode($manifest, JSON_THROW_ON_ERROR));
        file_put_contents($directory . '/benchmarks/composer.lock', json_encode($lock, JSON_THROW_ON_ERROR));
        try {
            $process = proc_open([PHP_BINARY, '-r', $code], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $directory);
            $this->assertIsResource($process);
            fclose($pipes[0]);
            stream_get_contents($pipes[1]);
            stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            return proc_close($process);
        } finally {
            unlink($directory . '/benchmarks/composer.json');
            unlink($directory . '/benchmarks/composer.lock');
            rmdir($directory . '/benchmarks');
            rmdir($directory);
        }
    }

    /** @return list<string> */
    private function benchmarkAuditPhpBlocks(): array
    {
        $job = $this->extractJob($this->readProjectFile('.github/workflows/quality.yml'), 'benchmark-policy');
        preg_match_all("/php -r '([^']+)'/s", $job, $matches);
        return $matches[1];
    }

    /** @param array<string, mixed>|string $audit */
    private function runBenchmarkAuditPhp(string $code, array|string $audit, ?string $rc): int
    {
        $path = tempnam($this->root, '.evolve-benchmark-audit-');
        $this->assertNotFalse($path);
        file_put_contents($path, is_string($audit) ? $audit : json_encode($audit, JSON_THROW_ON_ERROR));
        $command = [PHP_BINARY, '-r', $code, $path];
        if ($rc !== null) {
            $command[] = $rc;
        }
        $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $this->assertIsResource($process);
        fclose($pipes[0]);
        stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($process);
        unlink($path);
        return $exit;
    }

    public function testLicenceCheckerEnforcesLockedProductionAndDevelopmentPolicy(): void
    {
        $content = $this->readProjectFile('tools/check-licenses.php');

        foreach (['MIT', 'BSD-3-Clause', 'Apache-2.0'] as $license) {
            $this->assertMatchesPattern('/[\'"]' . preg_quote($license, '/') . '[\'"]/', $content);
        }

        foreach ([
            '/packages-dev/',
            '/packages/',
            '/composer\.lock/',
            '/json_decode/',
            '/license/',
            '/version/',
            '/exit\(1\)|return\s+1/',
            '/missing/i',
            '/unapproved|not approved/i',
        ] as $pattern) {
            $this->assertMatchesPattern($pattern, $content);
        }

        foreach ([
            '/curl_|file_get_contents\(\s*[\'"]https?:/i',
            '/jetbrains\/phpstorm-stubs/i',
            '/ignore|allow-failure|bypass|exception/i',
            '/GPL-3\.0-only|MPL-2\.0|proprietary/',
        ] as $pattern) {
            $this->assertDoesNotMatchPattern($pattern, $content);
        }
    }

    public function testPolicyWorkflowRunsSupplyChainGateWithoutRenamingRequiredJobs(): void
    {
        $workflow = $this->readProjectFile('.github/workflows/quality.yml');
        $policyJob = $this->extractJob($workflow, 'policy');

        $this->assertMatchesPattern('/name:\s*Policy \(PHP 8\.4\)/', $policyJob);
        $this->assertMatchesPattern('/name:\s*Workspace quality \(PHP \$\{\{ matrix\.php \}\}\)/', $workflow);
        $this->assertStringContainsString('composer supply-chain', $policyJob);
        $this->assertSame(1, preg_match_all('/composer supply-chain/', $workflow, $matches));
        $this->assertBefore(
            'composer install --no-interaction --no-progress --prefer-dist',
            'composer supply-chain',
            $policyJob,
        );
        $this->assertBefore(
            'composer supply-chain',
            'php vendor/bin/phpunit --configuration phpunit.xml.dist tests/Architecture tests/Documentation',
            $policyJob,
        );
        $this->assertMatchesPattern('/^permissions:\s*\R\s{2}contents:\s*read\s*$/m', $workflow);
        $this->assertDoesNotMatchPattern('/composer supply-chain/', $this->extractJob($workflow, 'workspace-quality'));
    }

    public function testEveryComposerInstallHasVerifiedIdentityAuditAndLockIntegrity(): void
    {
        $quality = $this->readProjectFile('.github/workflows/quality.yml');
        $documentation = $this->readProjectFile('.github/workflows/documentation.yml');
        $redis = $this->readProjectFile('.github/workflows/redis-compatibility.yml');
        $expectedHash = '04f8b003da4e3a2459056591fbfebd02b4dc3e5adeb158616b90cf55a65113ec';

        foreach ([$quality, $documentation, $redis] as $workflow) {
            $this->assertStringContainsString($expectedHash, $workflow);
            $this->assertDoesNotMatchPattern('/tools:\s*composer:v2/', $workflow);
            $this->assertDoesNotMatchPattern('/continue-on-error:\s*true|\|\|\s*(?:true|:)/', $workflow);
        }

        foreach (['policy', 'workspace-quality'] as $jobName) {
            $this->assertAuditedInstall($this->extractJob($quality, $jobName));
        }
        $this->assertBenchmarkAuditedInstall($this->extractJob($quality, 'benchmark-policy'));
        $this->assertAuditedInstall($this->extractJob($documentation, 'build'));
        $this->assertSame([], $this->composerInstallViolations($this->extractJob($redis, 'consumer')));
    }

    public function testComposerInstallPolicyRejectsIdentityAuditAndIntegrityMutations(): void
    {
        $job = $this->extractJob($this->readProjectFile('.github/workflows/quality.yml'), 'workspace-quality');
        $this->assertSame([], $this->composerInstallViolations($job));
        $check = 'sha256sum --check --status "$RUNNER_TEMP/root-lock.sha256"';
        $firstCheck = strpos($job, $check);
        $this->assertNotFalse($firstCheck);
        $secondCheck = strpos($job, $check, $firstCheck + strlen($check));
        $this->assertNotFalse($secondCheck);
        $lastCheck = strrpos($job, $check);
        $this->assertNotFalse($lastCheck);

        $mutations = [
            'missing pin' => str_replace('tools: composer:2.11.3', 'tools: composer:v2', $job),
            'wrong pin' => str_replace('tools: composer:2.11.3', 'tools: composer:2.11.2', $job),
            'missing digest' => preg_replace('/^.*04f8b003da4e3a2459056591fbfebd02b4dc3e5adeb158616b90cf55a65113ec.*\R/m', '', $job),
            'wrong digest' => str_replace('04f8b003da4e3a2459056591fbfebd02b4dc3e5adeb158616b90cf55a65113ec', str_repeat('0', 64), $job),
            'wrong artifact' => str_replace('"$composer_phar" | sha256sum', '"$(command -v composer)" | sha256sum', $job),
            'install before audit' => str_replace('composer audit --locked', 'composer install --locked', $job),
            'missing audit' => preg_replace('/^.*composer audit .*\R/m', '', $job),
            'audit failure bypass' => str_replace('composer audit --locked --abandoned=fail --no-plugins --no-interaction', 'composer audit --locked --abandoned=fail --no-plugins --no-interaction || true', $job),
            'conditional audit bypass' => str_replace('      - name: Audit locked root dependencies before install', "      - name: Audit locked root dependencies before install\n        if: false", $job),
            'continue on error' => str_replace('      - name: Audit locked root dependencies before install', "      - name: Audit locked root dependencies before install\n        continue-on-error: true", $job),
            'scripts enabled' => str_replace(' --no-scripts --no-plugins', ' --no-plugins', $job),
            'plugins enabled' => str_replace(' --no-scripts --no-plugins', ' --no-scripts', $job),
            'missing pre-audit hash' => preg_replace('/^.*sha256sum composer\.lock > .*\R/m', '', $job),
            'missing post-audit check' => preg_replace('/^.*sha256sum --check --status .*\R/m', '', $job, 1),
            'missing pre-install check' => substr_replace($job, '', $secondCheck, strlen($check)),
            'missing post-install check' => substr_replace($job, '', $lastCheck, strlen($check)),
        ];

        foreach ($mutations as $name => $mutated) {
            $this->assertIsString($mutated, $name);
            $this->assertNotSame($job, $mutated, $name . ' must change the fixture');
            $this->assertNotSame([], $this->composerInstallViolations($mutated), $name . ' must be rejected');
        }
    }

    private function assertAuditedInstall(string $job): void
    {
        $this->assertSame([], $this->composerInstallViolations($job));
        $this->assertStringContainsString('tools: composer:2.11.3', $job);
        $this->assertStringContainsString('04f8b003da4e3a2459056591fbfebd02b4dc3e5adeb158616b90cf55a65113ec', $job);
        $this->assertStringContainsString('sha256sum --check --status', $job);
        $this->assertStringContainsString("Composer version 2\\.11\\.3", $job);
        $this->assertDoesNotMatchPattern('/^\s*(?:if|continue-on-error):/m', $job);
        $validate = strpos($job, 'composer validate');
        $audit = strpos($job, 'composer audit');
        $install = strpos($job, 'composer install');
        $hash = strpos($job, 'sha256sum --check --status');
        $version = strpos($job, '"$composer_phar" --version --no-ansi');
        $lockCheck = strpos($job, 'sha256sum --check --status', $install === false ? 0 : $install);
        $this->assertNotFalse($validate);
        $this->assertNotFalse($audit);
        $this->assertNotFalse($install);
        $this->assertNotFalse($version);
        $this->assertNotFalse($lockCheck);
        $this->assertTrue($hash < $version && $version < $validate && $validate < $audit && $audit < $install && $install < $lockCheck);
        $this->assertMatchesPattern('/composer audit[^\r\n]*--locked[^\r\n]*--abandoned=fail[^\r\n]*--no-plugins/', $job);
        $this->assertMatchesPattern('/composer install[^\r\n]*--no-scripts --no-plugins/', $job);
    }

    private function assertBenchmarkAuditedInstall(string $job): void
    {
        $this->assertStringContainsString('tools: composer:2.11.3', $job);
        $this->assertStringContainsString('04f8b003da4e3a2459056591fbfebd02b4dc3e5adeb158616b90cf55a65113ec', $job);
        $this->assertStringContainsString('set -euo pipefail', $job);
        $this->assertDoesNotMatchPattern('/continue-on-error:\s*true|\|\|\s*(?:true|:)/', $job);
        foreach ([
            'composer validate --working-dir=benchmarks --strict --check-lock --no-plugins',
            'sha256sum benchmarks/composer.lock > "$RUNNER_TEMP/benchmark-lock.sha256"',
            'PH11-9-7-BENCH-DOCTRINE-20261210',
            'gmdate("Y-m-d") >= "2027-03-10"',
            '$owners !== ["phpbench/phpbench"]',
            'isset($manifest["config"]["policy"]["abandoned"]["ignore"])',
            'isset($manifest["config"]["audit"]["ignore-abandoned"])',
            '$manifest["config"]["policy"]["abandoned"]["ignore"] = $expected;',
            'unfiltered_rc=$?',
            '"$RUNNER_TEMP/benchmark-audit-unfiltered.json" "$unfiltered_rc"',
            '$audit["advisories"] !== []',
            '$audit["abandoned"] !== ["doctrine/annotations" => null]',
            '$audit["filter"] !== []',
            '$audit["cooldown"] !== []',
            'composer audit --working-dir=benchmarks --locked --abandoned=fail --format=json --no-plugins --no-interaction',
            '"$RUNNER_TEMP/benchmark-audit-disposition.json"',
            'sha256sum --check --status "$RUNNER_TEMP/benchmark-lock.sha256"',
            'composer install --working-dir=benchmarks --no-interaction --no-progress --prefer-dist --no-scripts --no-plugins',
        ] as $required) {
            $this->assertStringContainsString($required, $job);
        }
        $this->assertBefore('composer audit --working-dir=benchmarks --locked', 'unfiltered_rc=$?', $job);
        $this->assertBefore('unfiltered_rc=$?', 'composer audit --working-dir="$audit_dir" --locked', $job);
        $this->assertBefore('"$RUNNER_TEMP/benchmark-audit-disposition.json"', 'composer install --working-dir=benchmarks', $job);
        $this->assertSame(3, substr_count($job, 'sha256sum --check --status "$RUNNER_TEMP/benchmark-lock.sha256"'));
    }

    /** @return list<string> */
    private function composerInstallViolations(string $job): array
    {
        $violations = [];
        foreach ([
            'tools: composer:2.11.3',
            'composer_phar=$(readlink -f "$(type -P composer)")',
            '04f8b003da4e3a2459056591fbfebd02b4dc3e5adeb158616b90cf55a65113ec "$composer_phar" | sha256sum --check --status',
            '"$composer_phar" --version --no-ansi',
        ] as $identity) {
            if (strpos($job, $identity) === false) {
                $violations[] = 'Composer identity: ' . $identity;
            }
        }
        if (preg_match('/^\s*(?:if|continue-on-error):/m', $job)
            || preg_match('/\|\|\s*(?:true|:)/', $job)) {
            $violations[] = 'failure bypass';
        }
        if (!preg_match('/^\s*composer validate [^\r\n]+$/m', $job, $validateMatch)
            || !preg_match('/^\s*composer audit [^\r\n]+$/m', $job, $auditMatch)
            || !preg_match('/^\s*composer install [^\r\n]+$/m', $job, $installMatch)) {
            $violations[] = 'validate, audit and install required';
            return $violations;
        }
        $validate = strpos($job, $validateMatch[0]);
        $audit = strpos($job, $auditMatch[0]);
        $install = strpos($job, $installMatch[0]);
        if (strpos($auditMatch[0], '--locked --abandoned=fail --no-plugins --no-interaction') === false
            || strpos($installMatch[0], '--no-scripts --no-plugins') === false) {
            $violations[] = 'safe audit and install flags required';
        }
        if (!preg_match('/^\s*sha256sum [^\r\n]*composer\.lock"? > "(?P<receipt>\$RUNNER_TEMP\/[^\"]+\.sha256)"$/m', $job, $hashMatch)) {
            $violations[] = 'pre-audit lock capture required';
            return $violations;
        }
        $capture = strpos($job, $hashMatch[0]);
        $checkLine = 'sha256sum --check --status "' . $hashMatch['receipt'] . '"';
        $checks = [];
        $from = 0;
        while (($position = strpos($job, $checkLine, $from)) !== false) {
            $checks[] = $position;
            $from = $position + strlen($checkLine);
        }
        if (count($checks) !== 3 || !($validate < $capture && $capture < $audit
            && $audit < $checks[0] && $checks[0] < $checks[1] && $checks[1] < $install
            && $install < $checks[2])) {
            $violations[] = 'capture and three checks must surround audit and install';
        }
        $quotedCheck = preg_quote($checkLine, '/');
        if (!preg_match('/composer audit[^\r\n]*\R\s*' . $quotedCheck . '/', $job)
            || !preg_match('/' . $quotedCheck . '\R\s*composer install[^\r\n]*\R\s*' . $quotedCheck . '/', $job)) {
            $violations[] = 'checks must immediately follow audit and surround install';
        }
        if (strpos($job, 'set -euo pipefail') === false) {
            $violations[] = 'fail-closed shell required';
        }
        return $violations;
    }

    public function testDocumentationRecordsSupplyChainSecurityBoundaries(): void
    {
        $readme = $this->readProjectFile('DEVELOPMENT.md');
        $changelog = $this->readProjectFile('CHANGELOG.md');

        foreach ([
            '/## Supply-Chain Security/',
            '/composer security:audit/',
            '/composer licenses:check/',
            '/composer supply-chain/',
            '/committed lockfile|lockfile.*committed/i',
            '/abandoned packages fail|fail.*abandoned packages/i',
            '/require-dev.*included|development dependencies.*included/i',
            '/production and development.*packages|packages.*production and development/i',
            '/MIT/',
            '/BSD-3-Clause/',
            '/Apache-2\.0/',
            '/engineering.*policy|policy.*engineering/i',
            '/not legal advice|not a legal opinion/i',
            '/unknown|new licence/i',
            '/deliberate review/i',
            '/no advisory suppression|advisory suppression.*no/i',
            '/network access|remote advisory/i',
            '/quality.*distinct|distinct.*quality/i',
            '/Dependabot.*\//i',
            '/GitHub Actions/',
            '/GitHub settings/i',
            '/vulnerability alerts|security updates/i',
            '/jetbrains\/phpstorm-stubs/i',
            '/distribution|attribution/i',
        ] as $pattern) {
            $this->assertMatchesPattern($pattern, $readme);
        }

        $this->assertMatchesPattern('/Phase 2\.9A/i', $changelog);
        $this->assertMatchesPattern('/supply-chain/i', $changelog);
    }

    private function extractJob(string $workflow, string $job): string
    {
        $this->assertSame(1, preg_match('/^jobs:\s*\R(?P<jobs>.*)\z/ms', $workflow, $jobsMatch), 'Workflow jobs block should exist.');
        $pattern = '/^\s{2}' . preg_quote($job, '/') . ':\s*\R(?P<job>.*?)(?=^\s{2}[a-zA-Z0-9_-]+:\s*|\z)/ms';

        $this->assertSame(1, preg_match($pattern, $jobsMatch['jobs'], $matches), 'Missing job: ' . $job);

        return $matches['job'];
    }

    private function assertBefore(string $first, string $second, string $content): void
    {
        $firstPosition = strpos($content, $first);
        $secondPosition = strpos($content, $second);

        $this->assertNotFalse($firstPosition, 'Expected to find: ' . $first);
        $this->assertNotFalse($secondPosition, 'Expected to find: ' . $second);
        $this->assertLessThan($secondPosition, $firstPosition, $first . ' should appear before ' . $second);
    }

    /** @return list<string> */
    private function evolvePathPackages(): array
    {
        return [
            'evolvephp/contracts',
            'evolvephp/core',
            'evolvephp/http',
            'evolvephp/module',
            'evolvephp/plugin',
            'evolvephp/testing',
        ];
    }

    private function projectPath(string $path): string
    {
        return $this->root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $path);
    }

    private function readProjectFile(string $path): string
    {
        $fullPath = $this->projectPath($path);
        $this->assertFileExists($fullPath, $path . ' should exist before it is read.');

        $content = file_get_contents($fullPath);
        $this->assertNotFalse($content, $path . ' should be readable.');

        return $content;
    }

    /** @return array<string, mixed> */
    private function readJsonFile(string $path): array
    {
        $content = $this->readProjectFile($path);
        $decoded = json_decode($content, true);

        $this->assertSame(JSON_ERROR_NONE, json_last_error(), $path . ' should contain valid JSON: ' . json_last_error_msg());
        $this->assertIsArray($decoded);

        return $decoded;
    }

    private function assertMatchesPattern(string $pattern, string $content): void
    {
        $this->assertSame(1, preg_match($pattern, $content), 'Failed asserting that content matches ' . $pattern);
    }

    private function assertDoesNotMatchPattern(string $pattern, string $content): void
    {
        $this->assertSame(0, preg_match($pattern, $content), 'Failed asserting that content does not match ' . $pattern);
    }
}
