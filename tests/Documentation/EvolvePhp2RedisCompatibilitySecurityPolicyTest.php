<?php

use PHPUnit\Framework\TestCase;

final class EvolvePhp2RedisCompatibilitySecurityPolicyTest extends TestCase
{
    private const WORKFLOW = '.github/workflows/redis-compatibility.yml';

    public function testIsolatedConsumerAuditsResolvedLockBeforeInstallation(): void
    {
        $workflow = file_get_contents(dirname(__DIR__, 2) . '/' . self::WORKFLOW);
        self::assertIsString($workflow);
        self::assertSame([], self::consumerPolicyViolations($workflow));
    }

    public function testUnassuredLiveRedisServiceCannotRun(): void
    {
        $workflow = file_get_contents(dirname(__DIR__, 2) . '/' . self::WORKFLOW);
        self::assertIsString($workflow);
        self::assertStringNotContainsString('    services:', $workflow);
        self::assertStringNotContainsString('php tools/validate-redis-compatibility.php --live', $workflow);
        self::assertStringContainsString('Live Redis compatibility suspended pending image assurance', $workflow);
        self::assertStringContainsString('tools: composer:2.11.3', $workflow);
        self::assertStringContainsString('test "$composer_version" = 2.11.3', $workflow);
        self::assertStringContainsString('04f8b003da4e3a2459056591fbfebd02b4dc3e5adeb158616b90cf55a65113ec', $workflow);
    }

    public function testConsumerPolicyRejectsUnsafeMutations(): void
    {
        $workflow = file_get_contents(dirname(__DIR__, 2) . '/' . self::WORKFLOW);
        self::assertIsString($workflow);

        $reordered = str_replace('composer audit --working-dir=', 'composer temporary-verb --working-dir=', $workflow);
        $reordered = str_replace('composer install --working-dir=', 'composer audit --working-dir=', $reordered);
        $reordered = str_replace('composer temporary-verb --working-dir=', 'composer install --working-dir=', $reordered);

        $mutations = [
            'install during resolution' => str_replace(' --no-install', '', $workflow),
            'missing audit' => preg_replace('/^\s*composer audit .*\R/m', '', $workflow),
            'audit after install' => $reordered,
            'abandoned packages accepted' => str_replace('--abandoned=fail', '--abandoned=ignore', $workflow),
            'plugins enabled during audit' => preg_replace('/^(\s*composer audit .*?) --no-plugins/m', '$1', $workflow),
            'scripts enabled at install' => preg_replace('/^(\s*composer install .*?) --no-scripts/m', '$1', $workflow),
            'plugins enabled at install' => preg_replace('/^(\s*composer install .*?) --no-plugins/m', '$1', $workflow),
            'audit failure ignored' => preg_replace('/^(\s*composer audit .*?)$/m', '$1 || true', $workflow),
            'audit step continue on error' => str_replace('      - name: Audit and install isolated consumer', "      - name: Audit and install isolated consumer\n        continue-on-error: true", $workflow),
            'consumer job continue on error' => str_replace('  consumer:', "  consumer:\n    continue-on-error: true", $workflow),
            'audit step disabled' => str_replace('      - name: Audit and install isolated consumer', "      - name: Audit and install isolated consumer\n        if: false", $workflow),
            'consumer job disabled' => str_replace('  consumer:', "  consumer:\n    if: false", $workflow),
            'audited lock not checked' => str_replace('sha256sum --check --status "$RUNNER_TEMP/redis-consumer-lock.sha256"', ':', $workflow),
            'extension path removed' => str_replace('client: [predis, extension]', 'client: [predis]', $workflow),
            'Predis path removed' => str_replace('client: [predis, extension]', 'client: [extension]', $workflow),
            'description removed' => preg_replace('/^            "description": [^\r\n]*\R/m', '', $workflow),
            'description blank' => str_replace('"description": "Isolated Redis PSR-16 compatibility test consumer."', '"description": ""', $workflow),
            'description invalid type' => str_replace('"description": "Isolated Redis PSR-16 compatibility test consumer."', '"description": 1', $workflow),
            'license removed' => preg_replace('/^            "license": [^\r\n]*\R/m', '', $workflow),
            'license invalid' => str_replace('"license": "BSD-3-Clause"', '"license": "Proprietary"', $workflow),
        ];

        foreach ($mutations as $name => $mutated) {
            self::assertIsString($mutated, $name);
            self::assertNotSame($workflow, $mutated, $name . ' must alter the fixture');
            self::assertNotSame([], self::consumerPolicyViolations($mutated), $name . ' must fail policy');
        }
    }

    /** @return list<string> */
    private static function consumerPolicyViolations(string $workflow): array
    {
        $violations = [];
        if (!str_contains($workflow, 'client: [predis, extension]')) {
            $violations[] = 'both clients required';
        }
        if (!str_contains($workflow, "matrix.client == 'extension' && 'redis'")) {
            $violations[] = 'native extension required';
        }
        if (!preg_match('/^  consumer:\R(?P<job>.*?)(?=^  [a-zA-Z0-9_-]+:\s*$|\z)/ms', $workflow, $jobMatch)) {
            $violations[] = 'consumer job required';
            return $violations;
        }
        $job = $jobMatch['job'];
        if (preg_match('/^    (?:continue-on-error|if):/m', $job)) {
            $violations[] = 'consumer job must not bypass audit';
        }
        if (!preg_match('/^      - name: Audit and install isolated consumer\R(?P<step>.*?)(?=^      - name:|\z)/ms', $job, $stepMatch)) {
            $violations[] = 'audit step required';
            return $violations;
        }
        $workflow = $stepMatch['step'];
        if (preg_match('/^        (?:continue-on-error|if):/m', $workflow)) {
            $violations[] = 'audit step must not bypass failures';
        }
        if (!preg_match('/^\s*set -euo pipefail\s*$/m', $workflow)) {
            $violations[] = 'fail closed shell required';
        }
        if (!preg_match('/^\s*cat > "\$RUNNER_TEMP\/redis-consumer\/composer\.json" <<JSON\R(?P<manifest>.*?)^\s*JSON\s*$/ms', $workflow, $manifestMatch)) {
            $violations[] = 'isolated consumer manifest required';
        } else {
            $manifest = json_decode($manifestMatch['manifest'], true);
            if (!is_array($manifest)
                || !isset($manifest['description'])
                || !is_string($manifest['description'])
                || trim($manifest['description']) === ''
                || ($manifest['license'] ?? null) !== 'BSD-3-Clause') {
                $violations[] = 'consumer description and BSD-3-Clause license required';
            }
        }

        $commands = [];
        $positions = [];
        foreach (['update', 'audit', 'install'] as $verb) {
            if (preg_match('/^\s*(composer ' . $verb . ' [^\r\n]+)$/m', $workflow, $match)) {
                $commands[$verb] = $match[1];
                $positions[$verb] = strpos($workflow, $match[1]);
            } else {
                $violations[] = $verb . ' command required';
            }
        }
        if (count($commands) !== 3) {
            return $violations;
        }
        if (!($positions['update'] < $positions['audit'] && $positions['audit'] < $positions['install'])) {
            $violations[] = 'resolve, audit, install order required';
        }
        $hashPosition = strpos($workflow, 'sha256sum "$RUNNER_TEMP/redis-consumer/composer.lock"');
        $checkLine = 'sha256sum --check --status "$RUNNER_TEMP/redis-consumer-lock.sha256"';
        $checkPositions = [];
        $offset = 0;
        while (($checkPosition = strpos($workflow, $checkLine, $offset)) !== false) {
            $checkPositions[] = $checkPosition;
            $offset = $checkPosition + strlen($checkLine);
        }
        if ($hashPosition === false || count($checkPositions) !== 3
            || !($positions['update'] < $hashPosition && $hashPosition < $positions['audit']
                && $positions['audit'] < $checkPositions[0] && $checkPositions[0] < $checkPositions[1]
                && $checkPositions[1] < $positions['install'] && $positions['install'] < $checkPositions[2])) {
            $violations[] = 'audited lock must be verified after audit, before install and after install';
        }
        foreach (['--no-install', '--no-scripts', '--no-plugins'] as $flag) {
            if (!str_contains($commands['update'], $flag)) {
                $violations[] = 'update requires ' . $flag;
            }
        }
        foreach (['--locked', '--abandoned=fail', '--no-plugins'] as $flag) {
            if (!str_contains($commands['audit'], $flag)) {
                $violations[] = 'audit requires ' . $flag;
            }
        }
        foreach (['--no-scripts', '--no-plugins'] as $flag) {
            if (!str_contains($commands['install'], $flag)) {
                $violations[] = 'install requires ' . $flag;
            }
        }
        if (preg_match('/\|\|\s*(?:true|:)|continue-on-error\s*:\s*true/', implode("\n", $commands))) {
            $violations[] = 'audit bypass forbidden';
        }
        if (!preg_match('/composer (?:update|audit|install) --working-dir="\$RUNNER_TEMP\/redis-consumer"/', $commands['update'])
            || !str_contains($commands['audit'], '--working-dir="$RUNNER_TEMP/redis-consumer"')
            || !str_contains($commands['install'], '--working-dir="$RUNNER_TEMP/redis-consumer"')) {
            $violations[] = 'commands must share isolated project';
        }

        return $violations;
    }
}
