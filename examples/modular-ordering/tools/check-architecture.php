<?php

declare(strict_types=1);

use Composer\InstalledVersions;
use Deptrac\Deptrac\Contract\Config\AnalyserConfig;
use Deptrac\Deptrac\Contract\Config\DeptracConfig;
use Evolve\Contracts\Component\ComponentDefinition;
use Evolve\Core\Component\ComponentGraphResolver;

/**
 * Exit 0: bounded checks pass; 1: policy/graph violation; 2: incomplete coverage;
 * 3: operational failure. All nonzero results fail CI.
 */
$check = (static function (): callable {
    $runChild = static function (array $command, string $directory, int $timeoutSeconds = 30): array {
        $pipes = [];
        $process = @proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $directory);
        if (! is_resource($process)) {
            throw new RuntimeException('Unable to start child process.');
        }
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $stdout = '';
        $stderr = '';
        $deadline = microtime(true) + $timeoutSeconds;
        $exit = -1;
        do {
            $stdout .= stream_get_contents($pipes[1]);
            $stderr .= stream_get_contents($pipes[2]);
            $status = proc_get_status($process);
            if (! $status['running']) {
                $exit = $status['exitcode'];
                break;
            }
            if (microtime(true) > $deadline) {
                proc_terminate($process);
                $stdout .= stream_get_contents($pipes[1]);
                $stderr .= stream_get_contents($pipes[2]);
                fclose($pipes[1]);
                fclose($pipes[2]);
                proc_close($process);
                throw new RuntimeException('Child process timed out.');
            }
            usleep(10000);
        } while (true);
        $stdout .= stream_get_contents($pipes[1]);
        $stderr .= stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $closed = proc_close($process);

        return [$exit >= 0 ? $exit : $closed, $stdout, $stderr];
    };

    $classIn = static function (string $source): ?string {
        $tokens = token_get_all($source, TOKEN_PARSE);
        $namespace = '';
        $declarations = [];
        $previous = null;
        foreach ($tokens as $index => $token) {
            if (! is_array($token)) {
                continue;
            }
            if ($token[0] === T_NAMESPACE) {
                $parts = [];
                for ($next = $index + 1; isset($tokens[$next]) && $tokens[$next] !== ';' && $tokens[$next] !== '{'; ++$next) {
                    if (is_array($tokens[$next]) && in_array($tokens[$next][0], [T_STRING, T_NAME_QUALIFIED, T_NS_SEPARATOR], true)) {
                        $parts[] = $tokens[$next][1];
                    }
                }
                $namespace = implode('', $parts);
            }
            if (in_array($token[0], [T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM], true)) {
                if ($previous === T_NEW || $previous === T_DOUBLE_COLON) {
                    continue;
                }
                $next = $index + 1;
                while (isset($tokens[$next]) && is_array($tokens[$next]) && $tokens[$next][0] === T_WHITESPACE) {
                    ++$next;
                }
                if (! isset($tokens[$next]) || ! is_array($tokens[$next]) || $tokens[$next][0] !== T_STRING) {
                    return null;
                }
                $declarations[] = $namespace . '\\' . $tokens[$next][1];
            }
            if (! in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                $previous = $token[0];
            }
        }

        return count($declarations) === 1 ? $declarations[0] : null;
    };

    return static function (
        string $root,
        string $php = PHP_BINARY,
        ?string $deptrac = null,
        ?string $autoload = null,
    ) use ($runChild, $classIn): int {
        $root = realpath($root) ?: $root;
        $deptrac ??= $root . '/vendor/bin/deptrac';
        $autoload ??= $root . '/vendor/autoload.php';
        try {
            if (! is_file($php) || ! is_file($deptrac) || ! is_file($autoload)) {
                throw new RuntimeException('PHP, Deptrac or Composer autoload is missing.');
            }

            $files = [];
            foreach (['src', 'config', 'bootstrap', 'bin', 'tools', 'tests'] as $directory) {
                $path = $root . '/' . $directory;
                if (! is_dir($path) || is_link($path)) {
                    fwrite(STDERR, 'Incomplete application directory: ' . $directory . PHP_EOL);
                    return 2;
                }
                $iterator = new RecursiveIteratorIterator(
                    new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
                );
                foreach ($iterator as $file) {
                    if ($file->isLink()) {
                        fwrite(STDERR, 'Symlinked application path is unsupported: ' . $file->getPathname() . PHP_EOL);
                        return 2;
                    }
                    if ($file->isFile() && strtolower($file->getExtension()) === 'php') {
                        $files[] = $file->getPathname();
                    }
                }
            }
            $files[] = $root . '/deptrac.php';
            sort($files);
            foreach ($files as $file) {
                if (! is_file($file) || is_link($file)) {
                    fwrite(STDERR, 'Missing or symlinked PHP file: ' . $file . PHP_EOL);
                    return 2;
                }
                [$code, $stdout, $stderr] = $runChild([$php, '-l', $file], $root);
                if ($code !== 0 || $stderr !== '') {
                    fwrite(STDERR, 'PHP lint failed: ' . $file . ' (exit ' . $code . ')' . PHP_EOL . $stdout . $stderr);
                    return 3;
                }
            }

            require_once $autoload;
            if (! InstalledVersions::isInstalled('deptrac/deptrac')
                || InstalledVersions::getPrettyVersion('deptrac/deptrac') !== '4.7.3') {
                throw new RuntimeException('Deptrac 4.7.3 is required.');
            }
            spl_autoload_register(static function (string $class) use ($root): void {
                if (str_starts_with($class, 'App\\')) {
                    $file = $root . '/src/' . str_replace('\\', '/', substr($class, 4)) . '.php';
                    if (is_file($file)) {
                        require $file;
                    }
                }
            });

            $policy = require $root . '/tools/architecture-policy.php';
            if (! is_array($policy) || ! isset($policy['modules'], $policy['sources'])
                || ! is_array($policy['modules']) || ! is_array($policy['sources'])) {
                throw new RuntimeException('Architecture policy is invalid.');
            }
            $expected = $policy['sources'];
            $descriptors = [];
            foreach ($policy['modules'] as $id => $module) {
                if (! is_string($id) || ! is_array($module)
                    || ! isset($module['namespace'], $module['directory'], $module['descriptor'], $module['entrypoint'])
                    || ! is_string($module['namespace']) || ! is_string($module['directory'])
                    || ! is_string($module['descriptor']) || ! is_string($module['entrypoint'])
                    || $module['descriptor'] !== $module['directory'] . '/module.php'
                    || ! str_starts_with($module['directory'], 'src/Modules/')
                    || ! str_starts_with($module['namespace'], 'App\\Modules\\')
                    || ! str_starts_with($module['entrypoint'], $module['namespace'])) {
                    throw new RuntimeException('Architecture module inventory is invalid.');
                }
                $descriptors[] = $module['descriptor'];
            }
            if (count(array_unique($descriptors)) !== count($descriptors)) {
                throw new RuntimeException('Architecture descriptor inventory is ambiguous.');
            }
            $actual = [];
            foreach ($files as $file) {
                $relative = str_replace('\\', '/', substr($file, strlen($root) + 1));
                if (str_starts_with($relative, 'src/')) {
                    $actual[] = $relative;
                }
            }
            sort($actual);
            $expectedPaths = [...array_keys($expected), ...$descriptors];
            sort($expectedPaths);
            if ($actual !== $expectedPaths || count(array_unique(array_values($expected))) !== count($expected)) {
                fwrite(STDERR, 'Application source inventory is incomplete or ambiguous.' . PHP_EOL);
                return 2;
            }
            foreach ($expected as $path => $class) {
                $owner = null;
                foreach ($policy['modules'] as $id => $module) {
                    if (str_starts_with($path, $module['directory'] . '/')) {
                        if ($owner !== null || ! str_starts_with($class, $module['namespace'])) {
                            fwrite(STDERR, 'Ambiguous source ownership: ' . $path . PHP_EOL);
                            return 2;
                        }
                        $owner = $id;
                    }
                }
                if (! is_string($path) || ! is_string($class)
                    || $owner === null
                    || ! str_starts_with($class, 'App\\')
                    || 'src/' . str_replace('\\', '/', substr($class, 4)) . '.php' !== $path
                    || $classIn((string) file_get_contents($root . '/' . $path)) !== $class) {
                    fwrite(STDERR, 'Source namespace/declaration mismatch: ' . $path . PHP_EOL);
                    return 2;
                }
                $source = (string) file_get_contents($root . '/' . $path);
                if (preg_match('/\bnew\s+(?:\$|\(\s*\$)|\$[A-Za-z_]\w*\s*::|\b(?:class_exists|interface_exists|trait_exists|enum_exists|is_a|is_subclass_of)\s*\(\s*\$|\bReflection(?:Class|Method|Property|Function|Object)\s*\(/i', $source) === 1) {
                    fwrite(STDERR, 'Dynamic class reference requires manual review: ' . $path . PHP_EOL);
                    return 2;
                }
            }

            $modules = require $root . '/config/modules.php';
            if (! is_array($modules) || ! isset($modules['definitions'], $modules['enabled'])
                || ! is_array($modules['definitions']) || ! is_array($modules['enabled'])) {
                throw new RuntimeException('Module configuration is invalid.');
            }
            $includedFiles = array_map(static fn(string $file): string => str_replace('\\', '/', $file), get_included_files());
            foreach ($policy['modules'] as $module) {
                $descriptorPath = realpath($root . '/' . $module['descriptor']);
                if ($descriptorPath === false || ! in_array(str_replace('\\', '/', $descriptorPath), $includedFiles, true)) {
                    fwrite(STDERR, 'Listed module descriptor was not loaded: ' . $module['descriptor'] . PHP_EOL);
                    return 2;
                }
            }
            $definitions = [];
            foreach ($modules['definitions'] as $definition) {
                if (! $definition instanceof ComponentDefinition) {
                    throw new RuntimeException('Module configuration has an invalid definition.');
                }
                $id = $definition->identifier()->value();
                if (! isset($policy['modules'][$id]) || isset($definitions[$id])) {
                    fwrite(STDERR, 'Descriptor identity is outside the module inventory.' . PHP_EOL);
                    return 2;
                }
                $definition->validate();
                $listed = require $root . '/' . $policy['modules'][$id]['descriptor'];
                if (! $listed instanceof ComponentDefinition
                    || $listed->identifier()->value() !== $id
                    || $listed->graphDeclaration() != $definition->graphDeclaration()) {
                    fwrite(STDERR, 'Configured graph differs from listed descriptor: ' . $id . PHP_EOL);
                    return 2;
                }
                $listed->validate();
                $entryPoint = $definition->createEntryPoint();
                $listedEntryPoint = $listed->createEntryPoint();
                if (! in_array($policy['modules'][$id]['entrypoint'], $expected, true)
                    || $entryPoint::class !== $policy['modules'][$id]['entrypoint']
                    || $listedEntryPoint::class !== $policy['modules'][$id]['entrypoint']) {
                    fwrite(STDERR, 'Module entry point differs from namespace inventory: ' . $id . PHP_EOL);
                    return 2;
                }
                $definitions[$id] = $definition;
            }
            if (array_keys($definitions) !== array_keys($policy['modules'])
                || $modules['enabled'] !== array_keys($policy['modules'])) {
                fwrite(STDERR, 'Enabled modules or descriptors differ from the policy inventory.' . PHP_EOL);
                return 2;
            }
            (new ComponentGraphResolver())->resolve(array_map(
                static fn(ComponentDefinition $definition) => $definition->graphDeclaration(),
                array_values($definitions),
            ));

            $configure = require $root . '/deptrac.php';
            if (! is_callable($configure)) {
                throw new RuntimeException('Deptrac configuration is invalid.');
            }
            $config = new DeptracConfig();
            $configure($config);
            $configArray = $config->toArray();
            $supportedKeys = ['paths', 'layers', 'ruleset', 'analyser', 'ignore_uncovered_internal_classes', 'cache_file'];
            if (($configArray['paths'] ?? null) !== [$root . '/src']
                || array_diff(array_keys($configArray), $supportedKeys) !== []
                || (isset($configArray['analyser'])
                    && $configArray['analyser'] !== AnalyserConfig::create()->toArray())
                || ($configArray['ignore_uncovered_internal_classes'] ?? null) !== true
                || ! array_key_exists('cache_file', $configArray)
                || $configArray['cache_file'] !== null
                || count($configArray['layers'] ?? []) !== 2 * count($policy['modules']) + 1) {
                throw new RuntimeException('Deptrac configuration does not cover the exact application source.');
            }
            $actualRules = [];
            foreach ($configArray['ruleset'] ?? [] as $rule) {
                if (! is_array($rule) || ! isset($rule['name']) || ! is_string($rule['name'])
                    || isset($actualRules[$rule['name']])) {
                    throw new RuntimeException('Deptrac ruleset is invalid.');
                }
                $name = $rule['name'];
                unset($rule['name']);
                $actualRules[$name] = array_values($rule);
            }
            $expectedRules = ['Framework' => ['Framework']];
            foreach ($policy['modules'] as $id => $module) {
                $expectedRules[$id . ':contracts'] = [$id . ':contracts'];
                $allowed = [$id . ':internal', $id . ':contracts', 'Framework'];
                foreach ($definitions[$id]->graphDeclaration()->relations()->dependencies() as $dependency) {
                    $allowed[] = $dependency->target()->value() . ':contracts';
                }
                $expectedRules[$id . ':internal'] = $allowed;
            }
            ksort($actualRules);
            ksort($expectedRules);
            if ($actualRules !== $expectedRules) {
                throw new RuntimeException('Deptrac ruleset differs from declared module boundaries.');
            }
            foreach ($expected as $class) {
                $matched = [];
                foreach ($configArray['layers'] as $layer) {
                    foreach ($layer['collectors'] ?? [] as $collector) {
                        if (($collector['type'] ?? null) !== 'classLike'
                            || ! is_string($collector['value'] ?? null)) {
                            throw new RuntimeException('Deptrac collector configuration is invalid.');
                        }
                        $matches = @preg_match('/' . $collector['value'] . '/', $class);
                        if ($matches === false) {
                            throw new RuntimeException('Deptrac collector regex is invalid.');
                        }
                        if ($matches === 1) {
                            $matched[] = $layer['name'];
                        }
                    }
                }
                $expectedLayer = null;
                foreach ($policy['modules'] as $id => $module) {
                    if (str_starts_with($class, $module['namespace'])) {
                        $expectedLayer = $id . (str_starts_with($class, $module['namespace'] . 'Contracts\\') ? ':contracts' : ':internal');
                    }
                }
                if ($matched !== [$expectedLayer]) {
                    fwrite(STDERR, 'Deptrac layer coverage is incomplete or overlapping: ' . $class . PHP_EOL);
                    return 2;
                }
            }

            [$code, $stdout, $stderr] = $runChild([
                $php, $deptrac, 'analyse', '--config-file=' . $root . '/deptrac.php',
                '--no-progress', '--report-uncovered', '--fail-on-uncovered', '--no-cache', '--formatter=json',
            ], $root);
            if ($stderr !== '') {
                throw new RuntimeException('Deptrac stderr: ' . $stderr);
            }
            $report = json_decode($stdout, true, 512, JSON_THROW_ON_ERROR);
            $counts = $report['Report'] ?? null;
            if (! is_array($counts)) {
                throw new RuntimeException('Deptrac JSON report is invalid.');
            }
            foreach (['Violations', 'Skipped violations', 'Uncovered', 'Warnings', 'Errors'] as $key) {
                if (! isset($counts[$key]) || ! is_int($counts[$key]) || $counts[$key] < 0) {
                    throw new RuntimeException('Deptrac JSON report count is invalid: ' . $key);
                }
            }
            if ($counts['Warnings'] > 0 || $counts['Errors'] > 0 || $counts['Skipped violations'] > 0) {
                throw new RuntimeException('Deptrac reported warnings, errors or skipped violations.');
            }
            if ($counts['Uncovered'] > 0) {
                fwrite(STDERR, $stdout . PHP_EOL);
                return 2;
            }
            if ($counts['Violations'] > 0 && $code === 1) {
                fwrite(STDERR, $stdout . PHP_EOL);
                return 1;
            }
            if ($code !== 0 || $counts['Violations'] !== 0) {
                throw new RuntimeException('Deptrac exit and report disagree (exit ' . $code . ').');
            }
            echo 'Application architecture check passed.' . PHP_EOL;
            return 0;
        } catch (\Evolve\Core\Exception\ComponentDependencyCycle|\Evolve\Core\Exception\MissingComponentDependency $exception) {
            fwrite(STDERR, 'Component graph violation: ' . $exception->getMessage() . PHP_EOL);
            return 1;
        } catch (Throwable $exception) {
            fwrite(STDERR, 'Architecture check operational failure: ' . $exception->getMessage() . PHP_EOL);
            return 3;
        }
    };
})();

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    exit($check(dirname(__DIR__)));
}

return $check;
