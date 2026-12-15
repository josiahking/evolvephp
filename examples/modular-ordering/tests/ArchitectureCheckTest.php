<?php

declare(strict_types=1);

namespace Tests;

use PHPUnit\Framework\TestCase;

final class ArchitectureCheckTest extends TestCase
{
    private ?string $temporaryRoot = null;

    protected function tearDown(): void
    {
        if ($this->temporaryRoot === null) {
            return;
        }
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->temporaryRoot, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $entry) {
            $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($this->temporaryRoot);
    }

    public function testArchitectureCheckPassesCandidateSource(): void
    {
        $check = require dirname(__DIR__) . '/tools/check-architecture.php';
        self::assertIsCallable($check);
        $root = dirname(__DIR__);
        $workspace = dirname(__DIR__, 3);
        $deptrac = is_file($root . '/vendor/bin/deptrac') ? $root . '/vendor/bin/deptrac' : $workspace . '/vendor/bin/deptrac';
        $autoload = is_file($root . '/vendor/autoload.php') ? $root . '/vendor/autoload.php' : $workspace . '/vendor/autoload.php';
        $this->expectOutputString('Application architecture check passed.' . PHP_EOL);
        self::assertSame(0, $check($root, PHP_BINARY, $deptrac, $autoload));
    }

    public function testUnclassifiedSourceFailsIncomplete(): void
    {
        $root = $this->copyProject();
        file_put_contents(
            $root . '/src/Modules/Orders/Application/Unmapped.php',
            '<?php namespace App\\Modules\\Orders\\Application; class Unmapped {}',
        );
        self::assertSame(2, $this->runCheck($root));
    }

    public function testUnclassifiedDescriptorFailsIncomplete(): void
    {
        $root = $this->copyProject();
        file_put_contents($root . '/src/Modules/Orders/Application/module.php', '<?php return [];');
        self::assertSame(2, $this->runCheck($root));
    }

    public function testConfiguredDescriptorMustComeFromListedPath(): void
    {
        $root = $this->copyProject();
        copy($root . '/src/Modules/Orders/module.php', $root . '/config/alternate.php');
        $config = $root . '/config/modules.php';
        file_put_contents($config, str_replace(
            "dirname(__DIR__) . '/src/Modules/Orders/module.php'",
            "__DIR__ . '/alternate.php'",
            (string) file_get_contents($config),
        ));
        self::assertSame(2, $this->runCheck($root));
    }

    public function testDescriptorEntryPointMustBelongToOwningNamespace(): void
    {
        $root = $this->copyProject();
        $descriptor = $root . '/src/Modules/Orders/module.php';
        $source = (string) file_get_contents($descriptor);
        $source = str_replace(
            'use App\\Modules\\Orders\\OrdersModule;',
            'use App\\Modules\\Catalog\\CatalogModule;',
            $source,
        );
        file_put_contents($descriptor, str_replace('OrdersModule::class', 'CatalogModule::class', $source));
        self::assertSame(2, $this->runCheck($root));
    }

    public function testConfiguredGraphMustMatchLoadedDescriptor(): void
    {
        $root = $this->copyProject();
        $alternate = $root . '/config/alternate.php';
        $source = (string) file_get_contents($root . '/src/Modules/Orders/module.php');
        $source = str_replace("        new ComponentGraphRelations([\n            new ComponentDependency(new ComponentIdentifier('app/catalog'), ComponentDependencyKind::Required),\n        ]),", '        new ComponentGraphRelations(),', $source);
        file_put_contents($alternate, $source);
        $config = $root . '/config/modules.php';
        file_put_contents($config, str_replace(
            "require dirname(__DIR__) . '/src/Modules/Orders/module.php'",
            "(static function () { require dirname(__DIR__) . '/src/Modules/Orders/module.php'; return require __DIR__ . '/alternate.php'; })()",
            (string) file_get_contents($config),
        ));
        self::assertSame(2, $this->runCheck($root));
    }

    public function testUndeclaredPublicContractDependencyFailsPolicy(): void
    {
        $root = $this->copyProject();
        $descriptor = $root . '/src/Modules/Orders/module.php';
        $source = (string) file_get_contents($descriptor);
        $source = str_replace("        new ComponentGraphRelations([\n            new ComponentDependency(new ComponentIdentifier('app/catalog'), ComponentDependencyKind::Required),\n        ]),", '        new ComponentGraphRelations(),', $source);
        file_put_contents($descriptor, $source);
        self::assertSame(1, $this->runCheck($root));
    }

    public function testReflectionBasedDynamicDependencyFailsIncomplete(): void
    {
        $root = $this->copyProject();
        $source = $root . '/src/Modules/Orders/Application/PlaceOrder.php';
        file_put_contents($source, file_get_contents($source)
            . PHP_EOL . 'function inspect(string $class): \\ReflectionClass { return new \\ReflectionClass($class); }');
        self::assertSame(2, $this->runCheck($root));
    }

    public function testBroadenedDeptracRulesFailOperationally(): void
    {
        $root = $this->copyProject();
        $config = $root . '/deptrac.php';
        $source = (string) file_get_contents($config);
        file_put_contents($config, str_replace('$ids[$id][\'contracts\'], $framework]', '$ids[$id][\'contracts\'], $framework, $ids[\'app/catalog\'][\'internal\']]', $source));
        self::assertSame(3, $this->runCheck($root));
    }

    public function testMalformedCollectorFailsOperationally(): void
    {
        $root = $this->copyProject();
        $config = $root . '/deptrac.php';
        $source = (string) file_get_contents($config);
        file_put_contents($config, str_replace(
            "ClassLikeConfig::create('^' . \$prefix . '(?!Contracts\\\\).*')",
            "ClassLikeConfig::create('[')",
            $source,
        ));
        self::assertSame(3, $this->runCheck($root));
    }

    public function testInvalidPhpFailsOperationallyEvenIfDeptracWouldExitZero(): void
    {
        $root = $this->copyProject();
        file_put_contents($root . '/src/Modules/Orders/Application/PlaceOrder.php', '<?php broken {');
        self::assertSame(3, $this->runCheck($root));
    }

    public function testDynamicClassNameFailsIncomplete(): void
    {
        $root = $this->copyProject();
        file_put_contents(
            $root . '/src/Modules/Orders/Application/PlaceOrder.php',
            file_get_contents($root . '/src/Modules/Orders/Application/PlaceOrder.php')
                . PHP_EOL . 'function dynamic(string $class): object { return new $class(); }',
        );
        self::assertSame(2, $this->runCheck($root));
    }

    public function testForbiddenInternalCrossModuleTypeFailsPolicy(): void
    {
        $root = $this->copyProject();
        $this->addForbiddenDependency($root);
        self::assertSame(1, $this->runCheck($root));
    }

    public function testExcludedInventoriedSourceCannotHideForbiddenDependency(): void
    {
        $root = $this->copyProject();
        $this->addForbiddenDependency($root);
        $this->appendDeptracConfiguration(
            $root,
            '$config->excludeFiles(\'#/src/Modules/Orders/Application/PlaceOrder\\.php$#\');',
        );

        $this->expectOutputString('');
        self::assertSame(3, $this->runCheck($root));
    }

    public function testNarrowedAnalyserCannotHideForbiddenDependency(): void
    {
        $root = $this->copyProject();
        $this->addForbiddenDependency($root);
        $this->appendDeptracConfiguration(
            $root,
            '$config->analyser(\\Deptrac\\Deptrac\\Contract\\Config\\AnalyserConfig::create([\\Deptrac\\Deptrac\\Contract\\Config\\EmitterType::FUNCTION_TOKEN]));',
        );

        $this->expectOutputString('');
        self::assertSame(3, $this->runCheck($root));
    }

    public function testExplicitDefaultAnalyserPreservesValidConfiguration(): void
    {
        $root = $this->copyProject();
        $this->appendDeptracConfiguration(
            $root,
            '$config->analyser(\\Deptrac\\Deptrac\\Contract\\Config\\AnalyserConfig::create());',
        );

        $this->expectOutputString('Application architecture check passed.' . PHP_EOL);
        self::assertSame(0, $this->runCheck($root));
    }

    public function testInvalidDeptracConfigFailsOperationally(): void
    {
        $root = $this->copyProject();
        file_put_contents($root . '/deptrac.php', '<?php throw new RuntimeException("invalid config");');
        self::assertSame(3, $this->runCheck($root));
    }

    public function testMissingAnalyzerFailsOperationally(): void
    {
        $root = $this->copyProject();
        self::assertSame(3, $this->runCheck($root, $root . '/missing-deptrac'));
    }

    private function runCheck(string $root, ?string $deptrac = null): int
    {
        $workspace = dirname(__DIR__, 3);
        $deptrac ??= is_file(dirname(__DIR__) . '/vendor/bin/deptrac')
            ? dirname(__DIR__) . '/vendor/bin/deptrac' : $workspace . '/vendor/bin/deptrac';
        $autoload = is_file(dirname(__DIR__) . '/vendor/autoload.php')
            ? dirname(__DIR__) . '/vendor/autoload.php' : $workspace . '/vendor/autoload.php';
        $check = require dirname(__DIR__) . '/tools/check-architecture.php';

        return $check($root, PHP_BINARY, $deptrac, $autoload);
    }

    private function addForbiddenDependency(string $root): void
    {
        $file = $root . '/src/Modules/Orders/Application/PlaceOrder.php';
        $source = (string) file_get_contents($file);
        $changed = str_replace(
            'private ProductCatalog $catalog',
            'private ProductCatalog $catalog, private \\App\\Modules\\Catalog\\Infrastructure\\InMemoryProductCatalog $internal',
            $source,
        );
        self::assertNotSame($source, $changed);
        file_put_contents($file, $changed);
    }

    private function appendDeptracConfiguration(string $root, string $statement): void
    {
        $file = $root . '/deptrac.php';
        $source = (string) file_get_contents($file);
        $changed = str_replace("\n};", "\n    " . $statement . "\n};", $source);
        self::assertNotSame($source, $changed);
        file_put_contents($file, $changed);
    }

    private function copyProject(): string
    {
        $source = dirname(__DIR__);
        $target = sys_get_temp_dir() . '/evolvephp-modular-check-' . bin2hex(random_bytes(6));
        self::assertTrue(mkdir($target));
        $this->temporaryRoot = $target;
        $directory = new \RecursiveDirectoryIterator($source, \FilesystemIterator::SKIP_DOTS);
        $filtered = new \RecursiveCallbackFilterIterator($directory, static function (\SplFileInfo $entry): bool {
            return ! ($entry->isDir() && in_array($entry->getFilename(), ['vendor', '.git'], true));
        });
        $iterator = new \RecursiveIteratorIterator($filtered);
        foreach ($iterator as $entry) {
            if (! $entry->isFile()) {
                continue;
            }
            $relative = substr($entry->getPathname(), strlen($source) + 1);
            if (str_starts_with(str_replace('\\', '/', $relative), 'vendor/')
                || $relative === 'composer.lock') {
                continue;
            }
            $destination = $target . '/' . $relative;
            if (! is_dir(dirname($destination))) {
                mkdir(dirname($destination), 0777, true);
            }
            copy($entry->getPathname(), $destination);
        }

        return $target;
    }
}
