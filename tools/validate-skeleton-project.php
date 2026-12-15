<?php declare(strict_types=1);

require_once __DIR__ . '/release-validation-common.php';

final class SkeletonProjectValidator
{
    private const BETA_VERSION = '2.0.0-beta.1';

    private ReleaseValidationProcessRunner $runner;

    public function __construct()
    {
        $this->runner = new ReleaseValidationProcessRunner();
    }

    public function validate(string $root, ?string $composer): void
    {
        $sourceState = captureSourceState($this->runner, $root);
        $temp = createTemporaryDirectory('evolvephp-skeleton-validation-');
        $failure = null;

        try {
            $this->validateInTemporaryProject($root, $temp, $composer);
        } catch (ReleaseValidationFailure $exception) {
            $failure = $exception;
        } finally {
            try {
                $this->stage('[13/13] Cleaning up and preserving source state');
                $temp->cleanup();
                assertSourceStatePreserved($this->runner, $root, $sourceState);
            } catch (ReleaseValidationFailure $exception) {
                $failure ??= $exception;
            }
        }

        if ($failure !== null) {
            throw $failure;
        }
    }

    private function validateInTemporaryProject(string $root, ReleaseValidationTemporaryDirectory $temp, ?string $composer): void
    {
        $application = $temp->child('application');

        if (file_exists($application)) {
            releaseValidationFail('Temporary application target already exists before create-project.');
        }

        $this->stage('[1/13] Preparing offline repositories');
        $lockedVendorPackages = loadSkeletonLockedPackageRepositoryPackages($root);
        $offlineVendorRepository = $this->prepareOfflineVendorRepository($root, $temp, $lockedVendorPackages);

        $this->stage('[2/13] Running Composer create-project');
        $this->runner->mustRun(
            withComposerCommand(array(
                'create-project',
                '--no-interaction',
                '--no-progress',
                '--no-ansi',
                '--no-scripts',
                '--no-audit',
                '--add-repository',
                '--repository=' . json_encode(array('packagist.org' => false), JSON_THROW_ON_ERROR),
                '--repository=' . json_encode($this->skeletonRepository($root), JSON_THROW_ON_ERROR),
                '--repository=' . json_encode($this->frameworkRepository($root), JSON_THROW_ON_ERROR),
                '--repository=' . json_encode($this->vendorRepository($offlineVendorRepository, $lockedVendorPackages), JSON_THROW_ON_ERROR),
                'evolvephp/skeleton',
                $application,
                self::BETA_VERSION,
            ), $composer),
            null,
            $this->composerEnvironment($temp),
            '[2/13] Running Composer create-project',
        );

        if (!is_dir($application)) {
            releaseValidationFail('Composer create-project did not create the application directory.');
        }

        $this->stage('[3/13] Validating generated manifest');
        $this->restoreDistributedManifest($root, $application);
        $this->validateGeneratedManifest($application);
        $this->runner->mustRun(
            withComposerCommand(array('--working-dir=' . $application, 'validate', '--strict', '--no-check-lock', '--no-ansi'), $composer),
            null,
            $this->composerEnvironment($temp),
            '[3/13] Validating generated manifest',
        );

        $this->stage('[4/13] Validating installed packages');
        $this->validateInstalledPackages($root, $application, array('contracts', 'core', 'dev-tools', 'http', 'i18n', 'module', 'plugin', 'testing', 'view'));
        $this->assertPackageNotInstalled($application, 'view-twig');
        $this->assertPackageNotInstalled($application, 'view-blade');
        foreach (array('audit-log', 'webhooks', 'api-keys') as $module) {
            $this->assertPackageNotInstalled($application, $module);
        }

        $this->stage('[5/13] Running generated Doctor');
        $this->assertCommand('[5/13] Running generated Doctor', $application, array('doctor'), 0, null, '');

        $this->stage('[6/13] Running generated route:list');
        $this->assertCommand('[6/13] Running generated route:list', $application, array('route:list'), 0, 'No routes are configured.' . PHP_EOL, '');

        $this->stage('[7/13] Running generated module:new');
        $this->assertCommand('[7/13] Running generated module:new', $application, array('module:new', 'Billing'), 0, implode(PHP_EOL, array(
            'Created module app/billing.',
            'src/Modules/Billing/BillingModule.php',
            'src/Modules/Billing/module.php',
            'tests/Modules/Billing/BillingModuleTest.php',
            '',
        )), '');
        $this->assertCommand('[7/13] Running generated module:new', $application, ['module:new', 'Inventory', '--profile=modular'], 0, implode(PHP_EOL, [
            'Created module app/inventory.',
            'src/Modules/Inventory/InventoryModule.php',
            'src/Modules/Inventory/module.php',
            'tests/Modules/Inventory/InventoryModuleTest.php',
            'src/Modules/Inventory/Contracts/README.md',
            'src/Modules/Inventory/Application/README.md',
            'src/Modules/Inventory/Domain/README.md',
            'src/Modules/Inventory/Infrastructure/README.md',
            '',
        ]), '');

        $this->stage('[8/13] Running generated plugin:new');
        $this->assertCommand('[8/13] Running generated plugin:new', $application, array('plugin:new', 'Cache'), 0, implode(PHP_EOL, array(
            'Created plugin app/cache.',
            'src/Plugins/Cache/CachePlugin.php',
            'src/Plugins/Cache/plugin.php',
            'tests/Plugins/Cache/CachePluginTest.php',
            '',
        )), '');

        $this->stage('[9/13] Running generated test suite');
        $this->validateGeneratedStarterFiles($application);
        $this->runner->mustRun(
            array(PHP_BINARY, joinPaths($application, 'vendor/bin/phpunit'), '--configuration', 'phpunit.xml.dist'),
            $application,
            $this->composerEnvironment($temp),
            '[9/13] Running generated test suite',
        );

        $this->stage('[9/13] Validating independent module SDK consumer');
        $this->validateModuleSdkConsumer($root, $application, $temp, $composer, $offlineVendorRepository, $lockedVendorPackages);
        $this->stage('[9/13] Validating explicit first-party module installation');
        $this->validateFirstPartyModules($root, $application, $temp, $composer);
        $this->stage('[9/13] Validating modular reference source consumer');
        $this->validateModularReferenceConsumer($root, $temp, $composer);
        $this->stage('[10/13] Running collision and traversal checks');
        $this->assertCommand('[10/13] Running collision and traversal checks', $application, array('module:new', 'Billing'), 1, '', 'Refusing to overwrite existing file: src/Modules/Billing/BillingModule.php' . PHP_EOL);
        $this->assertCommand('[10/13] Running collision and traversal checks', $application, array('plugin:new', 'Cache'), 1, '', 'Refusing to overwrite existing file: src/Plugins/Cache/CachePlugin.php' . PHP_EOL);
        $this->assertCommand('[10/13] Running collision and traversal checks', $application, ['module:new', 'Inventory', '--profile=modular'], 1, '', 'Refusing to overwrite existing file: src/Modules/Inventory/InventoryModule.php' . PHP_EOL);
        $this->assertCommand('[10/13] Running collision and traversal checks', $application, ['module:new', 'Rejected', '--profile=unknown'], 2, '', 'Usage: module:new <StudlyName> [--profile=modular]' . PHP_EOL);
        $this->assertCommand('[10/13] Running collision and traversal checks', $application, ['module:new', 'Rejected', '--profile=modular', '--profile=modular'], 2, '', 'Usage: module:new <StudlyName> [--profile=modular]' . PHP_EOL);
        if (file_exists(joinPaths($application, 'src/Modules/Rejected'))) {
            releaseValidationFail('Invalid modular profile created an application module.');
        }
        $this->assertCommand('[10/13] Running collision and traversal checks', $application, array('module:new', '../Escape'), 2, '', 'Usage: module:new <StudlyName>' . PHP_EOL);
        $this->assertCommand('[10/13] Running collision and traversal checks', $application, array('plugin:new', '..\\Escape'), 2, '', 'Usage: plugin:new <StudlyName>' . PHP_EOL);
        $this->assertNoGeneratedFileOutsideApplication($temp, $application);
        $this->validateProductionInstall($root, $application, $temp, $composer);
        $this->assertCommand('[10/13] Running collision and traversal checks', $application, array(), 2, '', 'No command was specified.' . PHP_EOL);
        $this->assertCommand('[10/13] Running collision and traversal checks', $application, array('missing'), 2, '', 'Command "missing" was not found.' . PHP_EOL);
        $this->assertCommand('[10/13] Running collision and traversal checks', $application, array('route:list', '--json'), 2, '', 'The route:list command does not accept arguments or options.' . PHP_EOL);
    }

    private function validateModularReferenceConsumer(string $root, ReleaseValidationTemporaryDirectory $temp, ?string $composer): void
    {
        $source = joinPaths($root, 'examples/modular-ordering');
        $application = $temp->child('modular-reference');
        $this->copyDirectory($source, $application);
        $manifestPath = joinPaths($application, 'composer.json');
        $manifest = readJsonFile($manifestPath, 'modular reference composer.json');
        if (!is_array($manifest) || !is_array($manifest['require-dev'] ?? null)
            || ($manifest['require-dev']['deptrac/deptrac'] ?? null) !== '4.7.3') {
            releaseValidationFail('Modular reference must pin Deptrac 4.7.3 in development requirements.');
        }
        $packages = loadModularReferenceLockedPackageRepositoryPackages($root);
        $offlineRoot = $this->prepareOfflineVendorRepository(
            $root,
            new ReleaseValidationTemporaryDirectory($temp->child('modular-reference-repository')),
            $packages,
        );
        $manifest['repositories'] = [
            ['packagist.org' => false],
            $this->frameworkRepository($root),
            $this->vendorRepository($offlineRoot, $packages),
        ];
        if (file_put_contents($manifestPath, json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . PHP_EOL) === false) {
            releaseValidationFail('Unable to write temporary modular reference manifest.');
        }
        $environment = $this->composerEnvironment($temp);
        $this->runner->mustRun(withComposerCommand([
            'install', '--no-interaction', '--no-progress', '--no-ansi', '--no-scripts',
        ], $composer), $application, $environment, 'Installing modular reference development dependencies');
        if (!is_dir(joinPaths($application, 'vendor/deptrac/deptrac'))
            || !is_file(joinPaths($application, 'vendor/bin/deptrac'))
            || !is_dir(joinPaths($application, 'vendor/evolvephp/core'))) {
            releaseValidationFail('Modular reference development install is incomplete.');
        }
        $this->runner->mustRun(
            [PHP_BINARY, 'vendor/bin/phpunit', '--configuration', 'phpunit.xml.dist'],
            $application,
            $environment,
            'Testing modular reference consumer',
        );
        $this->runner->mustRun(
            [PHP_BINARY, 'tools/check-architecture.php'],
            $application,
            $environment,
            'Checking modular reference architecture',
        );
        $demo = $this->runner->mustRun(
            [PHP_BINARY, 'bin/order.php'],
            $application,
            $environment,
            'Running modular reference order',
        );
        if ($demo->stdout !== 'book x2 = 5000 cents' . PHP_EOL || $demo->stderr !== '') {
            releaseValidationFail('Modular reference order output does not match the source candidate.');
        }

        removeDirectory(joinPaths($application, 'vendor'), $application);
        $this->runner->mustRun(withComposerCommand([
            'install', '--no-dev', '--no-interaction', '--no-progress', '--no-ansi', '--no-scripts',
        ], $composer), $application, $environment, 'Installing modular reference production dependencies');
        foreach (['vendor/deptrac/deptrac', 'vendor/phpunit/phpunit'] as $devPath) {
            if (file_exists(joinPaths($application, $devPath))) {
                releaseValidationFail('Modular reference production install contains a development dependency: ' . $devPath);
            }
        }
        $demo = $this->runner->mustRun(
            [PHP_BINARY, 'bin/order.php'],
            $application,
            $environment,
            'Running modular reference production order',
        );
        if ($demo->stdout !== 'book x2 = 5000 cents' . PHP_EOL || $demo->stderr !== '') {
            releaseValidationFail('Modular reference production order output is invalid.');
        }
    }

    /**
     * @param list<array<string, mixed>> $lockedVendorPackages
     */
    private function validateModuleSdkConsumer(
        string $root,
        string $application,
        ReleaseValidationTemporaryDirectory $temp,
        ?string $composer,
        string $offlineVendorRepository,
        array $lockedVendorPackages,
    ): void {
        $fixture = joinPaths($root, 'tools/fixtures/module-sdk-independent-consumer.php');
        $package = $temp->child('independent-module');
        $this->runner->mustRun(
            array(PHP_BINARY, $fixture, 'prepare', $package),
            $root,
            array(),
            'Preparing independent module package',
        );

        $manifestPath = joinPaths($application, 'composer.json');
        $manifest = readJsonFile($manifestPath, 'generated skeleton composer.json');
        if (!is_array($manifest)) {
            releaseValidationFail('Generated skeleton manifest must decode to an object.');
        }
        $manifest['repositories'] = array(
            array('type' => 'path', 'url' => normalizePath($package), 'options' => array('symlink' => false)),
            $this->frameworkRepository($root),
            $this->vendorRepository($offlineVendorRepository, $lockedVendorPackages),
            array('packagist.org' => false),
        );
        if (file_put_contents($manifestPath, json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . PHP_EOL) === false) {
            releaseValidationFail('Unable to register offline module repository.');
        }

        // composer require writes the application-owned dependency and lockfile.
        $this->runner->mustRun(
            withComposerCommand(array(
                '--working-dir=' . $application,
                'require',
                'acme/module-sdk-billing:1.0.0',
                '--no-interaction',
                '--no-progress',
                '--no-ansi',
                '--no-scripts',
            ), $composer),
            null,
            $this->composerEnvironment($temp),
            'Installing independent module through Composer',
        );
        $this->runner->mustRun(
            array(PHP_BINARY, $fixture, 'verify', $application),
            $root,
            array(),
            'Verifying independent module SDK consumer',
        );
    }

    private function validateFirstPartyModules(string $root, string $application, ReleaseValidationTemporaryDirectory $temp, ?string $composer): void
    {
        $names = array('evolvephp/audit-log', 'evolvephp/webhooks', 'evolvephp/api-keys');
        $manifest = readJsonFile(joinPaths($application, 'composer.json'), 'skeleton module opt-in manifest');
        foreach ($names as $name) {
            if (isset($manifest['require'][$name]) || isset($manifest['require-dev'][$name])) {
                releaseValidationFail('First-party module was not absent before explicit application opt-in: ' . $name);
            }
        }
        $moduleRepository = $this->prepareSkeletonModuleSplitRepository($root, $temp);
        array_unshift($manifest['repositories'], $moduleRepository);
        if (file_put_contents(joinPaths($application, 'composer.json'), json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . PHP_EOL) === false) {
            releaseValidationFail('Unable to register isolated skeleton module split repository.');
        }
        $this->runner->mustRun(
            withComposerCommand(array(
                '--working-dir=' . $application, 'require',
                'evolvephp/audit-log:' . self::BETA_VERSION,
                'evolvephp/webhooks:' . self::BETA_VERSION,
                'evolvephp/api-keys:' . self::BETA_VERSION,
                '--no-interaction', '--no-progress', '--no-ansi', '--no-scripts', '--no-plugins', '--no-audit',
            ), $composer),
            null, $this->composerEnvironment($temp), 'Installing explicit first-party skeleton modules',
        );
        $manifest = readJsonFile(joinPaths($application, 'composer.json'), 'skeleton module opt-in manifest');
        foreach ($names as $name) {
            if (($manifest['require'][$name] ?? null) !== self::BETA_VERSION) {
                releaseValidationFail('Skeleton module opt-in did not remain application-owned: ' . $name);
            }
        }
        $this->validateInstalledPackages($root, $application, array('audit-log', 'webhooks', 'api-keys'));
        $this->verifyFirstPartyModules($root, $application, $temp->child('offline-skeleton-modules'));
    }

    /** @return array<string, mixed> */
    private function prepareSkeletonModuleSplitRepository(string $root, ReleaseValidationTemporaryDirectory $temp): array
    {
        $sourceSha = trim($this->runner->mustRun(array('git', '-C', $root, 'rev-parse', 'HEAD'))->stdout);
        $clone = $temp->child('module-monorepo');
        $this->runner->mustRun(array('git', 'clone', '--no-hardlinks', $root, $clone));
        $this->runner->mustRun(array('git', '-C', $clone, 'checkout', '--detach', $sourceSha));
        $snapshotRoot = $temp->child('offline-skeleton-modules');
        if (!mkdir($snapshotRoot, 0777, true) && !is_dir($snapshotRoot)) {
            releaseValidationFail('Unable to create skeleton module split snapshots.');
        }
        $versions = array();
        foreach (array('audit-log', 'webhooks', 'api-keys') as $slug) {
            $prefix = 'packages/' . $slug;
            $split = trim($this->runner->mustRun(array('git', '-C', $clone, 'subtree', 'split', '--prefix=' . $prefix, $sourceSha))->stdout);
            $splitRoot = $temp->child('module-splits/' . $slug);
            $this->runner->mustRun(array('git', 'clone', '--no-hardlinks', $clone, $splitRoot));
            $this->runner->mustRun(array('git', '-C', $splitRoot, 'checkout', '--detach', $split));
            $expectedTree = trim($this->runner->mustRun(array('git', '-C', $clone, 'rev-parse', $sourceSha . ':' . $prefix))->stdout);
            $actualTree = trim($this->runner->mustRun(array('git', '-C', $splitRoot, 'rev-parse', 'HEAD^{tree}'))->stdout);
            if ($actualTree !== $expectedTree) {
                releaseValidationFail('Skeleton module split tree differs from committed package tree: ' . $slug);
            }
            $target = joinPaths($snapshotRoot, $slug);
            if (!mkdir($target, 0777, true) && !is_dir($target)) {
                releaseValidationFail('Unable to create skeleton module package snapshot: ' . $slug);
            }
            $listing = $this->runner->mustRun(array('git', '-C', $splitRoot, 'ls-files', '--stage', '-z'))->stdout;
            foreach (explode("\0", rtrim($listing, "\0")) as $entry) {
                if (!preg_match('/^(100644|100755) [0-9a-f]{40,64} 0\t(.+)$/s', $entry, $match)) {
                    releaseValidationFail('Skeleton module split contains a symlink or unsupported entry: ' . $slug);
                }
                $relative = $match[2];
                $segments = explode('/', $relative);
                if (str_contains($relative, '\\') || str_contains($relative, ':')
                    || array_intersect($segments, array('', '.', '..', '.git')) !== array()
                ) {
                    releaseValidationFail('Unsafe skeleton module split file path: ' . $relative);
                }
                $source = joinPaths($splitRoot, $relative);
                $resolved = realpath($source);
                $splitResolved = realpath($splitRoot);
                if ($resolved === false || $splitResolved === false || is_link($source)
                    || !str_starts_with(normalizePath($resolved), rtrim(normalizePath($splitResolved), '/') . '/')
                ) {
                    releaseValidationFail('Unsafe skeleton module split source file: ' . $relative);
                }
                $destination = joinPaths($target, $relative);
                if (!is_dir(dirname($destination)) && !mkdir(dirname($destination), 0777, true)) {
                    releaseValidationFail('Unable to create skeleton module snapshot directory.');
                }
                if (!copy($source, $destination)) {
                    releaseValidationFail('Unable to copy skeleton module split file: ' . $relative);
                }
            }
            if ((readJsonFile(joinPaths($target, 'composer.json'), $slug . ' skeleton split')['name'] ?? null) !== 'evolvephp/' . $slug) {
                releaseValidationFail('Skeleton module split manifest identity changed: ' . $slug);
            }
            $versions['evolvephp/' . $slug] = self::BETA_VERSION;
        }
        return array(
            'type' => 'path', 'url' => normalizePath(joinPaths($snapshotRoot, '*')),
            'only' => array_keys($versions), 'canonical' => true,
            'options' => array('symlink' => false, 'versions' => $versions),
        );
    }

    private function verifyFirstPartyModules(string $root, string $application, string $snapshotRoot): void
    {
        $fixture = joinPaths($root, 'tools/fixtures/first-party-module-consumer.php');
        foreach (array('audit-log', 'webhooks', 'api-keys') as $slug) {
            $this->runner->mustRun(
                array(PHP_BINARY, $fixture, 'verify-skeleton', $application, $slug, $snapshotRoot),
                $application, array('COMPOSER_DISABLE_NETWORK' => '1'),
                'Verifying installed skeleton module ' . $slug,
            );
            $smoke = joinPaths($root, 'packages/' . $slug . '/tests/Fixtures/independent-composer-consumer/smoke.php');
            $copy = joinPaths($application, 'smoke-' . $slug . '.php');
            if (!copy($smoke, $copy)) {
                releaseValidationFail('Unable to copy installed skeleton smoke fixture: ' . $slug);
            }
            $this->runner->mustRun(
                array(PHP_BINARY, $copy), $application, array('COMPOSER_DISABLE_NETWORK' => '1'),
                'Running installed skeleton module smoke ' . $slug,
            );
        }
        $this->runner->mustRun(
            array(PHP_BINARY, $fixture, 'compose', $application, 'all', $snapshotRoot),
            $application, array('COMPOSER_DISABLE_NETWORK' => '1'),
            'Verifying explicit skeleton module composition',
        );
    }
    private function restoreDistributedManifest(string $root, string $application): void
    {
        $sourceManifest = file_get_contents(joinPaths($root, 'skeleton/composer.json'));

        if ($sourceManifest === false) {
            releaseValidationFail('Unable to read distributed skeleton composer.json.');
        }

        if (file_put_contents(joinPaths($application, 'composer.json'), $sourceManifest) === false) {
            releaseValidationFail('Unable to restore generated skeleton composer.json after repository injection.');
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function skeletonRepository(string $root): array
    {
        return array(
            'type' => 'path',
            'url' => normalizePath(joinPaths($root, 'skeleton')),
            'options' => array(
                'symlink' => false,
                'versions' => array(
                    'evolvephp/skeleton' => self::BETA_VERSION,
                ),
            ),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function frameworkRepository(string $root): array
    {
        return array(
            'type' => 'path',
            'url' => normalizePath(joinPaths($root, 'packages/*')),
            'options' => array(
                'symlink' => false,
                'versions' => $this->frameworkVersions($root),
            ),
        );
    }

    /**
     * @param list<array<string, mixed>> $packages
     * @return array<string, mixed>
     */
    private function vendorRepository(string $repositoryRoot, array $packages): array
    {
        $versions = $this->lockedPackageRepositoryVersions($packages);

        return array(
            'type' => 'path',
            'url' => normalizePath(joinPaths($repositoryRoot, '*/*')),
            'only' => array_keys($versions),
            'options' => array(
                'symlink' => false,
                'versions' => $versions,
            ),
        );
    }

    /**
     * @return array<string, string>
     */
    private function frameworkVersions(string $root): array
    {
        $versions = array();

        foreach (loadReleasePackages($root) as $package) {
            $versions[$package['name']] = self::BETA_VERSION;
        }

        ksort($versions);

        return $versions;
    }

    /**
     * @param list<array<string, mixed>> $packages
     * @return array<string, string>
     */
    private function lockedPackageRepositoryVersions(array $packages): array
    {
        $versions = array();

        foreach ($packages as $package) {
            $versions[$package['name']] = $package['version'];
        }

        ksort($versions);

        return $versions;
    }

    /**
     * @param list<array<string, mixed>> $packages
     */
    private function prepareOfflineVendorRepository(string $root, ReleaseValidationTemporaryDirectory $temp, array $packages): string
    {
        $repositoryRoot = $temp->child('offline-vendor');

        if (!mkdir($repositoryRoot, 0777, true) && !is_dir($repositoryRoot)) {
            releaseValidationFail('Unable to create offline vendor repository: ' . $repositoryRoot);
        }

        foreach ($packages as $package) {
            $source = joinPaths($root, 'vendor/' . $package['name']);
            $target = joinPaths($repositoryRoot, $package['name']);

            if (!is_dir($source)) {
                releaseValidationFail('Locked package is not installed locally for offline skeleton validation: ' . $package['name']);
            }

            $this->copyDirectory($source, $target);
        }

        return $repositoryRoot;
    }

    private function copyDirectory(string $source, string $target): void
    {
        $sourceRealPath = realpath($source);

        if ($sourceRealPath === false || !is_dir($sourceRealPath)) {
            releaseValidationFail('Unable to resolve offline repository source: ' . $source);
        }

        if (!mkdir($target, 0777, true) && !is_dir($target)) {
            releaseValidationFail('Unable to create offline repository target: ' . $target);
        }

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($sourceRealPath, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST
        );

        foreach ($iterator as $entry) {
            $relativePath = substr($entry->getPathname(), strlen($sourceRealPath) + 1);
            $targetPath = $target . DIRECTORY_SEPARATOR . $relativePath;

            if ($entry->isLink()) {
                releaseValidationFail('Refusing to copy symlink into offline repository: ' . $entry->getPathname());
            }

            if ($entry->isDir()) {
                if (!mkdir($targetPath, 0777, true) && !is_dir($targetPath)) {
                    releaseValidationFail('Unable to create offline repository directory: ' . $targetPath);
                }

                continue;
            }

            if (!copy($entry->getPathname(), $targetPath)) {
                releaseValidationFail('Unable to copy offline repository file: ' . $entry->getPathname());
            }
        }
    }

    private function validateGeneratedManifest(string $application): void
    {
        $manifest = readJsonFile(joinPaths($application, 'composer.json'), 'generated skeleton composer.json');

        if (!is_array($manifest)) {
            releaseValidationFail('Generated skeleton composer.json must decode to an object.');
        }

        if (($manifest['name'] ?? null) !== 'evolvephp/skeleton') {
            releaseValidationFail('Generated skeleton manifest package name changed.');
        }

        if (($manifest['type'] ?? null) !== 'project') {
            releaseValidationFail('Generated skeleton manifest type changed.');
        }

        if (($manifest['require']['php'] ?? null) !== '^8.4') {
            releaseValidationFail('Generated skeleton manifest PHP constraint changed.');
        }

        if (($manifest['require']['evolvephp/contracts'] ?? null) !== '^2.0') {
            releaseValidationFail('Generated skeleton manifest Contracts dependency changed.');
        }

        if (($manifest['require']['evolvephp/core'] ?? null) !== '^2.0') {
            releaseValidationFail('Generated skeleton manifest Core dependency changed.');
        }

        if (($manifest['require']['evolvephp/http'] ?? null) !== '^2.0') {
            releaseValidationFail('Generated skeleton manifest HTTP dependency changed.');
        }

        if (($manifest['require']['evolvephp/i18n'] ?? null) !== '^2.0') {
            releaseValidationFail('Generated skeleton manifest I18n dependency changed.');
        }

        if (($manifest['require']['evolvephp/module'] ?? null) !== '^2.0') {
            releaseValidationFail('Generated skeleton manifest Module dependency changed.');
        }

        if (($manifest['require']['evolvephp/plugin'] ?? null) !== '^2.0') {
            releaseValidationFail('Generated skeleton manifest Plugin dependency changed.');
        }

        if (($manifest['require']['evolvephp/view'] ?? null) !== '^2.0') {
            releaseValidationFail('Generated skeleton manifest View dependency changed.');
        }

        foreach (array('evolvephp/view-twig', 'evolvephp/view-blade') as $adapter) {
            if (isset($manifest['require'][$adapter]) || isset($manifest['require-dev'][$adapter])) {
                releaseValidationFail('Generated skeleton manifest must not install optional view adapter ' . $adapter . '.');
            }
        }

        foreach (array('evolvephp/audit-log', 'evolvephp/webhooks', 'evolvephp/api-keys') as $module) {
            if (isset($manifest['require'][$module]) || isset($manifest['require-dev'][$module])) {
                releaseValidationFail('Generated skeleton manifest must not install optional module ' . $module . '.');
            }
        }

        if (($manifest['require-dev']['evolvephp/dev-tools'] ?? null) !== '^2.0') {
            releaseValidationFail('Generated skeleton manifest DevTools development dependency changed.');
        }

        if (($manifest['require-dev']['evolvephp/testing'] ?? null) !== '^2.0') {
            releaseValidationFail('Generated skeleton manifest Testing development dependency changed.');
        }

        if (($manifest['require-dev']['phpunit/phpunit'] ?? null) !== '^13.2') {
            releaseValidationFail('Generated skeleton manifest PHPUnit development dependency changed.');
        }

        if (($manifest['autoload']['psr-4']['App\\'] ?? null) !== 'src/') {
            releaseValidationFail('Generated skeleton manifest App namespace mapping changed.');
        }

        if (($manifest['autoload-dev']['psr-4']['Tests\\'] ?? null) !== 'tests/') {
            releaseValidationFail('Generated skeleton manifest Tests namespace mapping changed.');
        }

        if (($manifest['scripts']['test'] ?? null) !== 'phpunit --configuration phpunit.xml.dist') {
            releaseValidationFail('Generated skeleton manifest test script changed.');
        }

        if (($manifest['minimum-stability'] ?? null) !== 'beta' || ($manifest['prefer-stable'] ?? null) !== true) {
            releaseValidationFail('Generated skeleton manifest prerelease stability policy changed.');
        }

        foreach (array('version', 'repositories') as $field) {
            if (array_key_exists($field, $manifest)) {
                releaseValidationFail('Generated skeleton manifest contains forbidden field: ' . $field);
            }
        }
    }

    /**
     * @param list<string> $packages
     */
    private function validateInstalledPackages(string $root, string $application, array $packages): void
    {
        foreach ($packages as $package) {
            $installedPath = joinPaths($application, 'vendor/evolvephp/' . $package);

            if (!is_dir($installedPath)) {
                releaseValidationFail('Generated project did not install evolvephp/' . $package . '.');
            }

            if (is_link($installedPath)) {
                releaseValidationFail('Generated project installed evolvephp/' . $package . ' as a symlink.');
            }

            $installedRealPath = realpath($installedPath);
            $sourceRealPath = realpath(joinPaths($root, 'packages/' . $package));

            if ($installedRealPath === false || $sourceRealPath === false) {
                releaseValidationFail('Unable to resolve installed package path for evolvephp/' . $package . '.');
            }

            if (normalizePath($installedRealPath) === normalizePath($sourceRealPath)
                || str_starts_with(normalizePath($installedRealPath), normalizePath($sourceRealPath) . '/')
            ) {
                releaseValidationFail('Generated project installed evolvephp/' . $package . ' from the source monorepo path.');
            }
        }
    }

    private function validateGeneratedStarterFiles(string $application): void
    {
        foreach (array(
            'src/Modules/Billing/BillingModule.php',
            'src/Modules/Billing/module.php',
            'tests/Modules/Billing/BillingModuleTest.php',
            'src/Plugins/Cache/CachePlugin.php',
            'src/Plugins/Cache/plugin.php',
            'tests/Plugins/Cache/CachePluginTest.php',
        ) as $relativePath) {
            $path = joinPaths($application, $relativePath);

            if (!is_file($path)) {
                releaseValidationFail('Generated starter file is missing: ' . $relativePath);
            }

            $realPath = realpath($path);
            $realApplication = realpath($application);

            if ($realPath === false || $realApplication === false || !str_starts_with($realPath, $realApplication . DIRECTORY_SEPARATOR)) {
                releaseValidationFail('Generated starter file escaped the application root: ' . $relativePath);
            }
        }
    }

    private function assertNoGeneratedFileOutsideApplication(ReleaseValidationTemporaryDirectory $temp, string $application): void
    {
        $applicationRealPath = realpath($application);

        if ($applicationRealPath === false) {
            releaseValidationFail('Unable to resolve generated application path.');
        }

        $escapeTarget = normalizePath($temp->child('Escape'));

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($temp->path, FilesystemIterator::SKIP_DOTS)
        );

        foreach ($iterator as $entry) {
            if (!$entry->isFile()) {
                continue;
            }

            $realPath = realpath($entry->getPathname());

            if ($realPath === false || str_starts_with($realPath, $applicationRealPath . DIRECTORY_SEPARATOR)) {
                continue;
            }

            $normalizedRealPath = normalizePath($realPath);

            if ($normalizedRealPath === $escapeTarget || str_starts_with($normalizedRealPath, $escapeTarget . '/')) {
                releaseValidationFail('Invalid generator input created a file outside the application root.');
            }
        }
    }

    private function validateProductionInstall(string $root, string $application, ReleaseValidationTemporaryDirectory $temp, ?string $composer): void
    {
        $this->stage('[11/13] Running Composer install --no-dev');
        removeDirectory(joinPaths($application, 'vendor'), $application);

        $this->runner->mustRun(
            withComposerCommand(array(
                '--working-dir=' . $application,
                'install',
                '--no-dev',
                '--no-interaction',
                '--no-progress',
                '--no-ansi',
                '--no-scripts',
            ), $composer),
            null,
            $this->composerEnvironment($temp),
            '[11/13] Running Composer install --no-dev',
        );

        $this->validateInstalledPackages($root, $application, array('contracts', 'core', 'http', 'i18n', 'module', 'plugin', 'view'));
        $this->validateInstalledPackages($root, $application, array('audit-log', 'webhooks', 'api-keys'));
        $this->assertPackageNotInstalled($application, 'dev-tools');
        $this->assertPackageNotInstalled($application, 'testing');
        $this->assertPackageNotInstalled($application, 'view-twig');
        $this->assertPackageNotInstalled($application, 'view-blade');
        $this->verifyFirstPartyModules($root, $application, $temp->child('offline-skeleton-modules'));

        $this->stage('[12/13] Running no-dev Doctor and route:list');
        $this->assertCommand('[12/13] Running no-dev Doctor and route:list', $application, array('doctor'), 0, null, '');
        $this->assertCommand('[12/13] Running no-dev Doctor and route:list', $application, array('route:list'), 0, 'No routes are configured.' . PHP_EOL, '');
    }

    private function assertPackageNotInstalled(string $application, string $package): void
    {
        $installedPath = joinPaths($application, 'vendor/evolvephp/' . $package);

        if (file_exists($installedPath)) {
            releaseValidationFail('Production no-dev install unexpectedly installed evolvephp/' . $package . '.');
        }
    }

    /**
     * @param list<string> $arguments
     */
    private function assertCommand(
        string $stage,
        string $application,
        array $arguments,
        int $expectedExitCode,
        ?string $expectedStdout,
        string $expectedStderr,
    ): void {
        $result = $this->runner->run(array(PHP_BINARY, 'bin/evolve', ...$arguments), $application, array(), $stage);

        if ($result->exitCode !== $expectedExitCode) {
            releaseValidationFail('Generated command failed with unexpected exit code during ' . $stage . ': ' . describeCommand($result->command) . "\n" . $result->output());
        }

        if ($expectedStdout !== null && $result->stdout !== $expectedStdout) {
            releaseValidationFail('Generated command stdout mismatch during ' . $stage . ' for ' . describeCommand($result->command) . '.');
        }

        if ($result->stderr !== $expectedStderr) {
            releaseValidationFail('Generated command stderr mismatch during ' . $stage . ' for ' . describeCommand($result->command) . '.');
        }
    }

    /**
     * @return array<string, string>
     */
    private function composerEnvironment(ReleaseValidationTemporaryDirectory $temp): array
    {
        return array(
            'COMPOSER_DISABLE_NETWORK' => '1',
            'COMPOSER_HOME' => $temp->child('composer-home'),
            'COMPOSER_CACHE_DIR' => $temp->child('composer-cache'),
        );
    }

    private function stage(string $message): void
    {
        echo $message . PHP_EOL;
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') !== __FILE__) {
    return;
}

try {
    $options = parseReleaseValidationArguments($argv, false);
    $validator = new SkeletonProjectValidator();
    $validator->validate($options['root'], $options['composer']);

    echo 'EvolvePHP skeleton create-project validation passed.' . PHP_EOL;
    echo 'Composer command: create-project' . PHP_EOL;
    echo 'COMPOSER_DISABLE_NETWORK: enabled' . PHP_EOL;
    echo 'Packagist: disabled' . PHP_EOL;
    echo 'First-party package path repositories: copied, not symlinked' . PHP_EOL;
    echo 'Generated composer validate --strict: pass' . PHP_EOL;
    echo 'Generated command doctor: pass' . PHP_EOL;
    echo 'Generated command route:list: No routes are configured.' . PHP_EOL;
    echo 'Generated command module:new Billing: pass' . PHP_EOL;
    echo 'Generated command plugin:new Cache: pass' . PHP_EOL;
    echo 'Generated application PHPUnit suite: pass' . PHP_EOL;
    echo 'Explicit Audit Log, Webhooks and API Keys install, composition and no-dev retention: pass' . PHP_EOL;
    echo 'Generated repeat scaffolds refuse overwrites: pass' . PHP_EOL;
    echo 'Generated invalid/path traversal names create nothing outside the application: pass' . PHP_EOL;
    echo 'Generated composer install --no-dev: pass' . PHP_EOL;
    echo 'Generated no-dev command doctor: pass' . PHP_EOL;
    echo 'Generated no-dev command route:list: No routes are configured.' . PHP_EOL;
    echo 'Generated missing-command behavior: Core usage errors preserved.' . PHP_EOL;
    echo 'Source repository state preserved.' . PHP_EOL;
    exit(0);
} catch (ReleaseValidationFailure $failure) {
    fwrite(STDERR, 'EvolvePHP skeleton create-project validation failed: ' . $failure->getMessage() . PHP_EOL);
    exit(1);
}
