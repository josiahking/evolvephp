<?php

use PHPUnit\Framework\TestCase;

final class EvolvePhp2PackageSkeletonTest extends TestCase
{
    public function testPackageComposerBinaryInventoryIsExplicit(): void
    {
        foreach ([
            'core' => ['bin/evolve'],
            'job' => null,
            'scheduler' => null,
            'migration' => null,
            'view' => null,
            'i18n' => null,
            'dev-tools' => ['bin/evolve-audit'],
            'contracts' => null,
            'cache-memory' => null,
            'session-contracts' => null,
            'lock-contracts' => null,
            'queue-contracts' => null,
            'queue-memory' => null,
            'storage-contracts' => null,
            'storage-local' => null,
            'secret-contracts' => null,
            'database-contracts' => null,
            'database-pdo' => null,
            'bridge-contracts' => null,
            'bridge-psr' => null,
            'bridge-laravel' => null,
            'bridge-symfony' => null,
            'bridge-remote' => null,
            'insight' => null,
            'observe' => null,
            'mcp' => null,
            'http' => null,
            'http-client' => null,
            'module' => null,
            'audit-log' => null,
            'webhooks' => null,
            'plugin' => null,
            'testing' => null,
        ] as $package => $expectedBin) {
            $manifestPath = dirname(__DIR__, 2) . sprintf('/packages/%s/composer.json', $package);

            self::assertFileExists($manifestPath);
            $manifest = json_decode(
                file_get_contents($manifestPath),
                true,
                flags: JSON_THROW_ON_ERROR,
            );

            if ($expectedBin === null) {
                self::assertArrayNotHasKey('bin', $manifest);
                continue;
            }

            foreach ($expectedBin as $binary) {
                self::assertFileExists(dirname(__DIR__, 2) . sprintf('/packages/%s/%s', $package, $binary));
            }

            self::assertSame($expectedBin, $manifest['bin'] ?? null);
        }
    }

    private string $root;

    protected function setUp(): void
    {
        $this->root = dirname(__DIR__, 2);
    }

    public function testExpectedPackageManifestsAndSourceDirectoriesExist(): void
    {
        foreach ($this->packages() as $package) {
            $this->assertFileExists(
                $this->projectPath($package['manifest']),
                $package['manifest'] . ' should exist.',
            );
            $this->assertTrue(
                is_dir($this->projectPath($package['src'])),
                $package['src'] . ' should exist as a source directory.',
            );
        }
    }

    public function testPackageManifestsDeclareAcceptedComposerMetadata(): void
    {
        foreach ($this->packages() as $package) {
            $manifest = $this->readJsonFile($package['manifest']);

            foreach (['name', 'description', 'type', 'license', 'require', 'autoload'] as $field) {
                $this->assertArrayHasKey($field, $manifest, $package['manifest'] . ' should contain ' . $field . '.');
            }

            $this->assertSame($package['name'], $manifest['name'], $package['manifest'] . ' should use the accepted package name.');
            $this->assertSame($package['description'], $manifest['description'], $package['manifest'] . ' should use the accepted description.');
            $this->assertSame('library', $manifest['type'], $package['manifest'] . ' should be a library package.');
            $this->assertSame('BSD-3-Clause', $manifest['license'], $package['manifest'] . ' should use the project licence.');
            $this->assertSame('^8.4', $manifest['require']['php'], $package['manifest'] . ' should require PHP ^8.4.');

            $this->assertArrayHasKey('psr-4', $manifest['autoload'], $package['manifest'] . ' should declare PSR-4 autoloading.');
            $this->assertSame(
                [$package['namespace'] => 'src/'],
                $manifest['autoload']['psr-4'],
                $package['manifest'] . ' should map the accepted namespace to src/.',
            );
        }
    }

    public function testPackageDependenciesFollowAcceptedInwardDirection(): void
    {
        foreach ($this->packages() as $package) {
            $manifest = $this->readJsonFile($package['manifest']);
            $expectedRequire = $package['require'];
            $actualRequire = $manifest['require'];

            ksort($expectedRequire);
            ksort($actualRequire);

            $this->assertSame(
                $expectedRequire,
                $actualRequire,
                $package['manifest'] . ' should declare only the accepted package dependencies.',
            );
        }
    }

    public function testProductionPackagesDoNotDependOnTestingAndGraphHasNoCycles(): void
    {
        $graph = [];

        foreach ($this->packages() as $package) {
            $manifest = $this->readJsonFile($package['manifest']);
            $dependencies = [];

            foreach ($manifest['require'] as $dependency => $constraint) {
                if (strpos($dependency, 'evolvephp/') === 0) {
                    $dependencies[] = $dependency;
                }
            }

            if ($package['name'] !== 'evolvephp/testing') {
                $this->assertNotContains(
                    'evolvephp/testing',
                    $dependencies,
                    $package['name'] . ' must not depend on evolvephp/testing.',
                );
            }

            $graph[$package['name']] = $dependencies;
        }

        $this->assertPackageGraphIsAcyclic($graph);
    }

    public function testObserveManifestDeclaresOpenTelemetryAndHttpServerTracingDependencyPolicy(): void
    {
        $manifest = $this->readJsonFile('packages/observe/composer.json');

        $this->assertSame(
            [
                'php' => '^8.4',
                'evolvephp/core' => '^2.0',
                'evolvephp/database-contracts' => '^2.0',
                'evolvephp/http' => '^2.0',
                'evolvephp/http-client' => '^2.0',
                'evolvephp/job' => '^2.0',
                'evolvephp/queue-contracts' => '^2.0',
                'evolvephp/storage-contracts' => '^2.0',
                'open-telemetry/api' => '^1.10',
                'open-telemetry/sem-conv' => '^1.44',
                'psr/http-client' => '^1.0',
                'psr/http-message' => '^1.1 || ^2.0',
                'psr/http-server-handler' => '^1.0',
                'psr/http-server-middleware' => '^1.0',
                'psr/simple-cache' => '^3.0',
            ],
            $manifest['require'],
        );
        $this->assertSame(
            'OpenTelemetry composition, execution, HTTP and infrastructure tracing, metrics, log correlation and bounded export-processing foundation for EvolvePHP 2.',
            $manifest['description'],
        );
        $this->assertSame(
            ['open-telemetry/sdk' => "Allows applications to use Observe's optional SDK resource, sampler, export-processing, reader and lifecycle integration surfaces."],
            $manifest['suggest'],
        );

        foreach (array_keys(array_merge($manifest['require'], $manifest['suggest'])) as $packageName) {
            if (!in_array($packageName, ['evolvephp/core', 'evolvephp/database-contracts', 'evolvephp/http', 'evolvephp/http-client', 'evolvephp/job', 'evolvephp/queue-contracts', 'evolvephp/storage-contracts'], true)) {
                $this->assertFalse(str_starts_with($packageName, 'evolvephp/'), 'Observe must not require unapproved first-party Evolve packages.');
            }

            $this->assertDoesNotMatchPattern('/exporter|otlp|auto-?instrument|opentelemetry$/i', $packageName);
        }

        $this->assertArrayNotHasKey('open-telemetry/sdk', $manifest['require']);
    }

    public function testPackageManifestsAvoidDeferredComposerPolicyFields(): void
    {
        $forbiddenFields = ['version', 'repositories', 'minimum-stability', 'prefer-stable'];

        foreach ($this->packages() as $package) {
            $manifest = $this->readJsonFile($package['manifest']);

            foreach ($forbiddenFields as $field) {
                $this->assertArrayNotHasKey($field, $manifest, $package['manifest'] . ' must not contain ' . $field . '.');
            }

            $this->assertArrayNotHasKey('files', $manifest['autoload'], $package['manifest'] . ' must not use autoload.files.');
            $this->assertFalse(
                isset($manifest['config']['platform']['php']),
                $package['manifest'] . ' must not emulate Composer platform PHP.',
            );
        }
    }

    public function testPackageSourcesMatchAcceptedPackageSourceInventory(): void
    {
        foreach ($this->acceptedPackageSourceInventories() as $sourceDirectory => $expectedFiles) {
            $fullSourceDirectory = $this->projectPath($sourceDirectory);

            $this->assertTrue(is_dir($fullSourceDirectory), $sourceDirectory . ' should exist before source files are inspected.');

            $this->assertSame(
                $expectedFiles,
                $this->phpFilesUnderSource($fullSourceDirectory),
                $sourceDirectory . ' should contain exactly the approved package PHP source inventory.',
            );
        }

        $this->assertFileDoesNotExist($this->projectPath('packages/contracts/src/.gitkeep'));
        $this->assertFileDoesNotExist($this->projectPath('packages/session-contracts/src/.gitkeep'));
        $this->assertFileDoesNotExist($this->projectPath('packages/bridge-contracts/src/.gitkeep'));
        $this->assertFileDoesNotExist($this->projectPath('packages/bridge-psr/src/.gitkeep'));
        $this->assertFileDoesNotExist($this->projectPath('packages/bridge-laravel/src/.gitkeep'));
        $this->assertFileDoesNotExist($this->projectPath('packages/bridge-symfony/src/.gitkeep'));
        $this->assertFileDoesNotExist($this->projectPath('packages/bridge-remote/src/.gitkeep'));
        $this->assertFileDoesNotExist($this->projectPath('packages/core/src/.gitkeep'));
        $this->assertFileDoesNotExist($this->projectPath('packages/job/src/.gitkeep'));
        $this->assertFileDoesNotExist($this->projectPath('packages/insight/src/.gitkeep'));
        $this->assertFileDoesNotExist($this->projectPath('packages/observe/src/.gitkeep'));
        $this->assertFileDoesNotExist($this->projectPath('packages/dev-tools/src/.gitkeep'));
        $this->assertFileDoesNotExist($this->projectPath('packages/http/src/.gitkeep'));
        $this->assertFileDoesNotExist($this->projectPath('packages/http-client/src/.gitkeep'));
        $this->assertFileDoesNotExist($this->projectPath('packages/module/src/.gitkeep'));
        $this->assertFileDoesNotExist($this->projectPath('packages/plugin/src/.gitkeep'));
        $this->assertFileDoesNotExist($this->projectPath('packages/testing/src/.gitkeep'));
    }

    public function testPackageOverviewDocumentsSkeletonBoundariesAndCompatibilityLimits(): void
    {
        $content = $this->readProjectFile('packages/README.md');
        $uninstalledHistory = 'not been installed or ' . 'runtime-tested';
        $phpCompatibilityHistory = 'Real PHP 8.4 and PHP 8.5 CI evidence is required before ' . 'compatibility is claimed';
        $probeHistory = 'temporary forbidden-edge ' . 'probe';

        $this->assertMatchesPattern('/# EvolvePHP 2 Packages/i', $content);
        $this->assertMatchesPattern('/skeleton|foundation|boundar/i', $content);
        $this->assertMatchesPattern('/runtime adapters remain deferred/i', $content);
        $this->assertMatchesPattern('/original 34.*published Beta distributions|published Beta distributions.*original 34/i', $content);
        $this->assertMatchesPattern('/PHP `?\^8\.4`?/i', $content);
        $this->assertMatchesPattern('/arrows.*dependency direction.*not lifecycle invocation/i', $content);
        $this->assertMatchesPattern('/no production dependency on Testing/i', $content);
        $this->assertMatchesPattern('/DEVELOPMENT\.md/i', $content);
        $this->assertMatchesPattern('/setup.*testing.*quality|testing.*quality.*setup|quality.*setup.*testing/is', $content);
        $this->assertMatchesPattern('/execution-scope foundation|execution scopes/i', $content);
        $this->assertMatchesPattern('/ResetParticipant|reset-participant/i', $content);
        $this->assertMatchesPattern('/execution identifiers?|execution context/i', $content);
        $this->assertMatchesPattern('/ExecutionOrchestrator|runtime-neutral execution orchestration/i', $content);
        $this->assertMatchesPattern('/quarantine/i', $content);
        $this->assertMatchesPattern('/generic Core instrumentation|generic execution-lifecycle observation/i', $content);
        $this->assertMatchesPattern('/minimal Core console foundation|runtime-neutral command foundation/i', $content);
        $this->assertMatchesPattern('/CommandRunner|CommandInput|CommandOutput|CommandResult/i', $content);
        $this->assertMatchesPattern('/CliCommand/i', $content);
        $this->assertMatchesPattern('/PSR HTTP.*middleware|PSR-15.*middleware|middleware.*PSR HTTP/is', $content);
        $this->assertMatchesPattern('/MiddlewarePipeline/i', $content);
        $this->assertMatchesPattern('/route definitions.*matching|RouteCollection.*RouteMatcher/is', $content);
        $this->assertMatchesPattern('/RouteCollection|RouteMatcher/i', $content);
        $this->assertMatchesPattern('/routed handler dispatch/is', $content);
        $this->assertMatchesPattern('/RoutingRequestHandler/i', $content);
        $this->assertMatchesPattern('/RouteNotFound|MethodNotAllowed/i', $content);
        $this->assertMatchesPattern('/HTTP execution-kernel integration/is', $content);
        $this->assertMatchesPattern('/HttpKernel/i', $content);
        $this->assertMatchesPattern('/ExecutionOrchestrator.*HttpRequest|HttpRequest.*ExecutionOrchestrator/is', $content);
        $this->assertMatchesPattern('/ExecutionOutcome/i', $content);
        $this->assertMatchesPattern('/RouteNotFound.*empty 404|empty 404.*RouteNotFound/is', $content);
        $this->assertMatchesPattern('/MethodNotAllowed.*empty 405|empty 405.*MethodNotAllowed/is', $content);
        $this->assertMatchesPattern('/response\/error.*health|response.*health handling/is', $content);
        $this->assertMatchesPattern('/ExecutionOutcomeResponseResolver/i', $content);
        $this->assertMatchesPattern('/LivenessHandler|ReadinessHandler/i', $content);
        $this->assertMatchesPattern('/ResponseEmitter/i', $content);
        $this->assertMatchesPattern('/runtime-neutral response-emission boundary|runtime-neutral response emission boundary/i', $content);
        $this->assertMatchesPattern('/response resolution.*emission|emission.*response resolution/is', $content);
        $this->assertMatchesPattern('/Runtime.*concrete transmission|concrete transmission.*Runtime/is', $content);
        $this->assertMatchesPattern('/Runtime.*quarantine.*recycle.*termination|quarantine.*recycle.*termination.*Runtime/is', $content);
        $this->assertMatchesPattern('/no concrete SAPI emitter|concrete SAPI emitter.*not/i', $content);
        $this->assertMatchesPattern('/concrete PSR-7 implementation.*not|no concrete PSR-7 implementation/i', $content);
        $this->assertMatchesPattern('/HTTP package foundation.*complete|complete.*HTTP package foundation/i', $content);
        $this->assertMatchesPattern('/complete production runtime.*deferred|production runtime.*still.*deferred/i', $content);
        $this->assertMatchesPattern('/OpenTelemetry propagation.*deferred|trace context.*OpenTelemetry.*deferred/is', $content);
        $this->assertMatchesPattern('/Runtime adapters.*deferred|Runtime.*adapters.*deferred/i', $content);
        $this->assertMatchesPattern('/Insight.*diagnostic-batch foundation|diagnostic-batch foundation.*Insight/is', $content);
        $this->assertMatchesPattern('/Observe.*OpenTelemetry.*deferred|OpenTelemetry.*Observe.*deferred/is', $content);

        foreach ($this->packages() as $package) {
            $this->assertStringContainsString($package['name'], $content);
            $this->assertStringContainsString($package['namespace'], $content);
        }

        $this->assertDoesNotMatchPattern('/Phase 2\.2 now provides/i', $content);
        $this->assertDoesNotMatchPattern('/Before Phase 2\.3/i', $content);
        $this->assertDoesNotMatchPattern('/' . preg_quote($uninstalledHistory, '/') . '/i', $content);
        $this->assertDoesNotMatchPattern('/' . preg_quote($phpCompatibilityHistory, '/') . '/i', $content);
        $this->assertDoesNotMatchPattern('/' . preg_quote($probeHistory, '/') . '/i', $content);
    }

    public function testContractsReadmeDocumentsComponentIdentityFoundation(): void
    {
        $content = $this->readProjectFile('packages/contracts/README.md');

        $this->assertMatchesPattern('/ComponentIdentifier/i', $content);
        $this->assertMatchesPattern('/ComponentType/i', $content);
        $this->assertMatchesPattern('/experimental/i', $content);
        $this->assertMatchesPattern('/identifier grammar/i', $content);
        $this->assertMatchesPattern('/no normalization|not normaliz/i', $content);
        $this->assertMatchesPattern('/Module.*Plugin.*identity vocabulary|Plugin.*Module.*identity vocabulary/is', $content);
        $this->assertMatchesPattern(
            '/identity value objects.*do not implement.*lifecycle entry points.*descriptor behavior.*discovery.*registration.*boot.*ready.*shutdown/is',
            $content,
        );
    }

    public function testPackageOverviewDocumentsComponentIdentityFoundationBoundary(): void
    {
        $content = $this->readProjectFile('packages/README.md');

        $this->assertMatchesPattern('/component identity vocabulary|shared identity vocabulary/i', $content);
        $this->assertMatchesPattern('/experimental shared identity vocabulary|shared experimental identity vocabulary/i', $content);
        $this->assertMatchesPattern('/ComponentIdentifier.*ComponentType|ComponentType.*ComponentIdentifier/is', $content);
        $this->assertStringContainsString(
            'The identity value objects do not themselves implement descriptor behavior, discovery, registration or lifecycle callbacks.',
            $content,
        );
        $this->assertMatchesPattern('/Module\/Plugin entry points.*implemented by separate lifecycle contracts|entry points.*separate lifecycle contracts/is', $content);
        $this->assertMatchesPattern('/descriptors?.*separate package|separate package.*descriptors?/i', $content);
        $this->assertMatchesPattern('/registration.*Core|Core.*registration/i', $content);
        $this->assertMatchesPattern('/Module discovery.*deferred|discovery remains deferred/i', $content);
        $this->assertMatchesPattern('/ComposerPluginDiscovery|packaged Plugin Composer discovery/i', $content);
    }

    public function testModuleAndPluginDescriptorFoundationIsDocumented(): void
    {
        $moduleReadme = $this->readProjectFile('packages/module/README.md');
        $pluginReadme = $this->readProjectFile('packages/plugin/README.md');
        $packagesReadme = $this->readProjectFile('packages/README.md');
        $changelog = $this->readProjectFile('CHANGELOG.md');

        foreach ([$moduleReadme, $pluginReadme, $packagesReadme] as $content) {
            $this->assertMatchesPattern('/experimental/i', $content);
            $this->assertMatchesPattern('/immutable descriptor/i', $content);
            $this->assertMatchesPattern('/EvolvePHP-major compatibility validation|EvolvePHP major compatibility validation/i', $content);
            $this->assertMatchesPattern('/graph validation.*resolution.*Core|Core.*graph validation.*resolution|handled by Core graph resolution/is', $content);
            $this->assertDoesNotMatchPattern('/(?:dependency resolution|graph validation).*remain deferred to Core graph resolution/i', $content);
            $this->assertMatchesPattern('/entry-point|lifecycle/is', $content);
            $this->assertMatchesPattern('/discovery.*deferred|deferred.*discovery/is', $content);
            $this->assertMatchesPattern('/enablement/i', $content);
        }

        $this->assertMatchesPattern('/Phase 5\.2/i', $changelog);
        $this->assertMatchesPattern('/immutable descriptor/i', $changelog);

        $this->assertMatchesPattern('/ModuleDescriptor/i', $moduleReadme);
        $this->assertMatchesPattern('/ComponentIdentifier/i', $moduleReadme);
        $this->assertMatchesPattern('/ComponentType::Module|hard-coded Module type/i', $moduleReadme);
        $this->assertMatchesPattern('/ModuleCompatibilityValidator/i', $moduleReadme);

        $this->assertMatchesPattern('/PluginDescriptor/i', $pluginReadme);
        $this->assertMatchesPattern('/ComponentIdentifier/i', $pluginReadme);
        $this->assertMatchesPattern('/ComponentType::Plugin|hard-coded Plugin type/i', $pluginReadme);
        $this->assertMatchesPattern('/PluginCompatibilityValidator/i', $pluginReadme);

        $this->assertMatchesPattern('/ModuleDescriptor/i', $packagesReadme);
        $this->assertMatchesPattern('/PluginDescriptor/i', $packagesReadme);
        $this->assertMatchesPattern('/not.*complete.*lifecycle|lifecycle.*not.*complete/is', $packagesReadme);
        $this->assertMatchesPattern('/Phase 5\.2.*ModuleDescriptor|ModuleDescriptor.*Phase 5\.2/is', $changelog);
        $this->assertMatchesPattern('/Phase 5\.2.*PluginDescriptor|PluginDescriptor.*Phase 5\.2/is', $changelog);
    }

    public function testGraphDeclarationVocabularyIsDocumentedWithoutResolutionClaims(): void
    {
        $contractsReadme = $this->readProjectFile('packages/contracts/README.md');
        $moduleReadme = $this->readProjectFile('packages/module/README.md');
        $pluginReadme = $this->readProjectFile('packages/plugin/README.md');
        $packagesReadme = $this->readProjectFile('packages/README.md');
        $changelog = $this->readProjectFile('CHANGELOG.md');

        foreach ([$contractsReadme, $moduleReadme, $pluginReadme, $packagesReadme] as $content) {
            $this->assertMatchesPattern('/experimental/i', $content);
            $this->assertMatchesPattern('/declaration vocabulary|graph declaration vocabulary/i', $content);
            $this->assertMatchesPattern('/required.*optional|optional.*required/is', $content);
            $this->assertMatchesPattern('/conflicts?.*declarative|declarative.*conflicts?/is', $content);
            $this->assertMatchesPattern('/ExactlyOne/i', $content);
            $this->assertMatchesPattern('/OneOrMore/i', $content);
            $this->assertMatchesPattern('/provided capability identifiers?|capability identifiers?.*provided/is', $content);
            $this->assertMatchesPattern('/canonical.*order|order.*canonical/is', $content);
            $this->assertMatchesPattern('/startup-order semantics|startup order.*semantics|no startup-order/i', $content);
            $this->assertMatchesPattern(
                '/do(?:es)? not.*(?:resolve|implement dependency resolution)|handled by Core graph resolution|Core owns graph validation/is',
                $content,
            );
            $this->assertMatchesPattern('/graph validation|graph resolution|dependency resolution/i', $content);
        }

        $this->assertMatchesPattern('/Phase 5\.3A/i', $changelog);
        $this->assertMatchesPattern('/Phase 5\.3B/i', $changelog);
        $this->assertMatchesPattern('/ComponentGraphDeclaration|graph declaration vocabulary/i', $changelog);

        foreach ([$moduleReadme, $pluginReadme] as $content) {
            $this->assertMatchesPattern('/graph validation.*resolution.*handled by Core|handled by Core graph resolution/i', $content);
            $this->assertDoesNotMatchPattern('/remain deferred to Core graph resolution/i', $content);
        }

        foreach ([$moduleReadme, $pluginReadme, $packagesReadme, $changelog] as $content) {
            $this->assertMatchesPattern('/graphDeclaration/i', $content);
            $this->assertMatchesPattern('/three-argument.*construction.*valid|construction.*three-argument.*valid/is', $content);
        }

        foreach ([$contractsReadme, $moduleReadme, $pluginReadme, $packagesReadme, $changelog] as $content) {
            $this->assertDoesNotMatchPattern('/composer\/semver/i', $content);
        }

        foreach ([$contractsReadme, $moduleReadme, $pluginReadme] as $content) {
            $this->assertDoesNotMatchPattern('/ProviderSelection|ProvidedCapability|CapabilityProvider|ProviderDescriptor/', $content);
        }
    }

    public function testContractsAndCoreDeclarePsrContainerInteroperabilityMetadata(): void
    {
        $contractsManifest = $this->readJsonFile('packages/contracts/composer.json');
        $coreManifest = $this->readJsonFile('packages/core/composer.json');

        $this->assertSame(
            '^1.1 || ^2.0',
            $contractsManifest['require']['psr/container'] ?? null,
            'Contracts should require PSR-11 for the public service-definition factory contract.',
        );
        $this->assertArrayNotHasKey(
            'provide',
            $contractsManifest,
            'Contracts must not advertise PSR-11 implementation metadata.',
        );
        $this->assertSame(
            '^1.1 || ^2.0',
            $coreManifest['require']['psr/container'] ?? null,
            'Core should require the approved PSR-11 container contract range.',
        );
        $this->assertSame(
            ['psr/container-implementation' => '1.0.0'],
            $coreManifest['provide'] ?? [],
            'Core should advertise the approved PSR-11 implementation metadata.',
        );

        foreach ($this->packages() as $package) {
            if ($package['name'] === 'evolvephp/contracts' || $package['name'] === 'evolvephp/core') {
                continue;
            }

            $manifest = $this->readJsonFile($package['manifest']);

            if (in_array($package['name'], ['evolvephp/audit-log', 'evolvephp/webhooks', 'evolvephp/api-keys'], true)) {
                $this->assertSame('^1.1 || ^2.0', $manifest['require']['psr/container'] ?? null);
                $this->assertArrayNotHasKey(
                    'provide',
                    $manifest,
                    'AuditLog must not advertise PSR-11 implementation metadata.',
                );

                continue;
            }

            $this->assertArrayNotHasKey(
                'psr/container',
                $manifest['require'],
                $package['manifest'] . ' must not require PSR-11 without an approved interoperability boundary.',
            );
            if ($package['name'] === 'evolvephp/cache-memory') {
                $this->assertArrayNotHasKey('psr/container-implementation', $manifest['provide']);

                continue;
            }

            $this->assertArrayNotHasKey(
                'provide',
                $manifest,
                $package['manifest'] . ' must not advertise PSR-11 implementation metadata.',
            );
        }
    }

    public function testRestrictedRegistrationIsDocumentedWithinAcceptedBoundaries(): void
    {
        $contractsReadme = $this->readProjectFile('packages/contracts/README.md');
        $coreReadme = $this->readProjectFile('packages/core/README.md');
        $packagesReadme = $this->readProjectFile('packages/README.md');
        $changelog = $this->readProjectFile('CHANGELOG.md');

        foreach ([$contractsReadme, $coreReadme, $packagesReadme] as $content) {
            $this->assertMatchesPattern('/ServiceDefinitionRegistrar/i', $content);
            $this->assertMatchesPattern('/experimental/i', $content);
            $this->assertMatchesPattern('/contribution-only|definition contribution/i', $content);
            $this->assertMatchesPattern('/ResolvedComponentGraph/i', $content);
            $this->assertMatchesPattern('/staged.*atomic|atomic.*staged/is', $content);
            $this->assertMatchesPattern('/publish(?:es)? nothing|nothing.*publish/is', $content);
            $this->assertMatchesPattern('/does not.*resolve services|does not.*construct services|no service construction/is', $content);
            $this->assertMatchesPattern('/does not.*freeze|no automatic.*freeze/is', $content);
            $this->assertMatchesPattern('/ApplicationKernel/i', $content);
            $this->assertMatchesPattern('/entry-point|lifecycle/i', $content);
            $this->assertMatchesPattern('/discovery.*deferred|deferred.*discovery/is', $content);
            $this->assertMatchesPattern('/enablement/i', $content);
        }

        $this->assertMatchesPattern('/Phase 5\.4/i', $changelog);
        $this->assertMatchesPattern('/ServiceDefinitionRegistrar/i', $changelog);
    }

    public function testComponentLifecycleOrchestrationIsDocumentedWithinAcceptedBoundaries(): void
    {
        $contractsReadme = $this->readProjectFile('packages/contracts/README.md');
        $moduleReadme = $this->readProjectFile('packages/module/README.md');
        $pluginReadme = $this->readProjectFile('packages/plugin/README.md');
        $coreReadme = $this->readProjectFile('packages/core/README.md');
        $packagesReadme = $this->readProjectFile('packages/README.md');
        $changelog = $this->readProjectFile('CHANGELOG.md');

        foreach ([$contractsReadme, $moduleReadme, $pluginReadme, $coreReadme, $packagesReadme, $changelog] as $content) {
            $this->assertMatchesPattern('/experimental/i', $content);
            $this->assertMatchesPattern('/ComponentEntryPoint/i', $content);
            $this->assertMatchesPattern('/register.*boot.*ready.*shutdown|boot.*ready.*shutdown/is', $content);
            $this->assertMatchesPattern('/discovery.*deferred|deferred.*discovery/is', $content);
            $this->assertMatchesPattern('/enablement/i', $content);
        }

        $this->assertMatchesPattern('/ComponentBootContext/i', $contractsReadme);
        $this->assertMatchesPattern('/application-lifecycle only|application lifecycle only/i', $contractsReadme);
        $this->assertMatchesPattern('/failure cleanup.*boot failure|boot failure.*failure cleanup/is', $contractsReadme);
        $this->assertMatchesPattern('/successful.*shutdown|shutdown.*successful/is', $contractsReadme);

        $this->assertMatchesPattern('/Evolve\\\\Module\\\\Module/i', $moduleReadme);
        $this->assertMatchesPattern('/extends.*ComponentEntryPoint|ComponentEntryPoint.*extends/is', $moduleReadme);
        $this->assertMatchesPattern('/descriptor discovery.*deferred|discovery.*deferred/is', $moduleReadme);

        $this->assertMatchesPattern('/Evolve\\\\Plugin\\\\Plugin/i', $pluginReadme);
        $this->assertMatchesPattern('/extends.*ComponentEntryPoint|ComponentEntryPoint.*extends/is', $pluginReadme);
        $this->assertMatchesPattern('/descriptor discovery.*deferred|discovery.*deferred/is', $pluginReadme);

        $this->assertMatchesPattern('/Core owns.*orchestration|orchestration.*Core owns/is', $coreReadme);
        $this->assertMatchesPattern('/registration.*freeze.*boot.*ready/is', $coreReadme);
        $this->assertMatchesPattern('/reverse.*shutdown|shutdown.*reverse/is', $coreReadme);
        $this->assertMatchesPattern('/startup cleanup|boot failure cleanup/i', $coreReadme);
        $this->assertMatchesPattern('/best-effort shutdown|shutdown.*best-effort/is', $coreReadme);
        $this->assertMatchesPattern('/no per-execution component lifecycle work|no request.*component lifecycle/i', $coreReadme);
        $this->assertMatchesPattern('/no Core dependency on Module\/Plugin|Core.*not.*Module.*Plugin/is', $coreReadme);

        foreach (preg_split('/\R/', $changelog) as $line) {
            if (stripos($line, 'package publication') !== false) {
                $this->assertSame(1, preg_match_all('/\bpackage publication\b/i', $line));
                $this->assertMatchesPattern('/\bNo\b[^.\r\n]*\bpackage publication\b[^.\r\n]*\b(?:is|was|has been)\s+claimed\b/i', $line);
            }
        }
        $this->assertDoesNotMatchPattern('/production readiness|hot unloading|runtime auto-discovery|telemetry integration|persistent runtime certification|benchmark superiority/i', $changelog);
    }

    public function testCoreGraphResolutionIsDocumentedWithinAcceptedBoundaries(): void
    {
        $coreReadme = $this->readProjectFile('packages/core/README.md');
        $packagesReadme = $this->readProjectFile('packages/README.md');
        $changelog = $this->readProjectFile('CHANGELOG.md');

        foreach ([$coreReadme, $packagesReadme] as $content) {
            $this->assertMatchesPattern('/experimental/i', $content);
            $this->assertMatchesPattern('/Core-owned graph validation|Core-owned.*graph.*resolution|Core owns graph validation|graph validation.*Core owns/is', $content);
            $this->assertMatchesPattern('/ComponentGraphResolver/i', $content);
            $this->assertMatchesPattern('/ResolvedComponentGraph/i', $content);
            $this->assertMatchesPattern('/CapabilityProviderSelection/i', $content);
            $this->assertMatchesPattern('/consumer-scoped.*provider selection|provider selection.*consumer-scoped/is', $content);
            $this->assertMatchesPattern('/required.*optional|optional.*required/is', $content);
            $this->assertMatchesPattern('/ExactlyOne/i', $content);
            $this->assertMatchesPattern('/OneOrMore/i', $content);
            $this->assertMatchesPattern('/deterministic.*dependency-first|dependency-first.*deterministic/is', $content);
            $this->assertMatchesPattern('/cycle.*canonical|canonical.*cycle/i', $content);
            $this->assertMatchesPattern(
                '/graph resolver remains separate from registration and boot|graph resolution.*separate from registration.*boot|graph validation\/resolution only/is',
                $content,
            );
            $this->assertMatchesPattern(
                '/graph resolution does not itself perform registration|does not.*perform registration|graph validation\/resolution only/is',
                $content,
            );
            $this->assertMatchesPattern('/discovery.*separate concern|discovery remains.*deferred|deferred.*discovery/is', $content);
            $this->assertMatchesPattern('/enablement|app-controlled enablement|application-controlled enablement/i', $content);
            $this->assertDoesNotMatchPattern('/composer\/semver/i', $content);
            $this->assertDoesNotMatchPattern('/implements?.*SemVer|SemVer.*implemented/i', $content);
        }

        $this->assertMatchesPattern('/Phase 5\.3B/i', $changelog);
        $this->assertMatchesPattern('/ComponentGraphResolver/i', $changelog);

        foreach ([$coreReadme, $packagesReadme] as $content) {
            $this->assertMatchesPattern('/Contracts declarations|Contracts graph declarations|consumes.*ComponentGraphDeclaration/is', $content);
            $this->assertMatchesPattern('/conflict.*validation|validates.*conflicts?/is', $content);
        }
    }

    public function testExplicitComponentBootstrapIsDocumentedWithinAcceptedBoundaries(): void
    {
        $contractsReadme = $this->readProjectFile('packages/contracts/README.md');
        $moduleReadme = $this->readProjectFile('packages/module/README.md');
        $pluginReadme = $this->readProjectFile('packages/plugin/README.md');
        $coreReadme = $this->readProjectFile('packages/core/README.md');
        $packagesReadme = $this->readProjectFile('packages/README.md');
        $changelog = $this->readProjectFile('CHANGELOG.md');

        foreach ([$contractsReadme, $moduleReadme, $pluginReadme, $coreReadme, $packagesReadme, $changelog] as $content) {
            $this->assertMatchesPattern('/experimental|pre-beta/i', $content);
            $this->assertMatchesPattern('/explicit/i', $content);
            $this->assertMatchesPattern('/Composer `extra`|Composer discovery|package scanning|automatic package scanning/i', $content);
            $this->assertMatchesPattern('/discovery.*deferred|deferred.*discovery|does not define package discovery/is', $content);
            $this->assertMatchesPattern('/automatic enablement.*deferred|self-enablement|app-controlled enablement|application-controlled enablement/i', $content);
            $this->assertMatchesPattern('/component versions|dependency version ranges|SemVer/i', $content);
        }

        $this->assertMatchesPattern('/ComponentDefinition/i', $contractsReadme);
        $this->assertMatchesPattern('/identifier.*type.*graphDeclaration|graph declaration.*entry-point/is', $contractsReadme);

        $this->assertMatchesPattern('/ModuleDefinition/i', $moduleReadme);
        $this->assertMatchesPattern('/ModuleCompatibilityValidator/i', $moduleReadme);
        $this->assertMatchesPattern('/entry-point class.*implements.*Module|implements.*Evolve\\\\Module\\\\Module/is', $moduleReadme);

        $this->assertMatchesPattern('/PluginDefinition/i', $pluginReadme);
        $this->assertMatchesPattern('/PluginCompatibilityValidator/i', $pluginReadme);
        $this->assertMatchesPattern('/entry-point class.*implements.*Plugin|implements.*Evolve\\\\Plugin\\\\Plugin/is', $pluginReadme);

        foreach ([$coreReadme, $packagesReadme, $changelog] as $content) {
            $this->assertMatchesPattern('/ComponentBootstrapper/i', $content);
            $this->assertMatchesPattern('/evolve\.components\.enabled/i', $content);
            $this->assertMatchesPattern('/disabled.*inert|inert.*disabled/i', $content);
            $this->assertMatchesPattern('/validat.*before.*entry-point creation|validat.*before.*creating|validate-all-before-create/i', $content);
            $this->assertMatchesPattern('/existing graph|graph resolver/i', $content);
            $this->assertMatchesPattern('/lifecycle coordinator/i', $content);
        }
    }

    public function testComposerPluginDiscoveryIsDocumentedWithinAcceptedBoundaries(): void
    {
        $pluginReadme = $this->readProjectFile('packages/plugin/README.md');
        $packagesReadme = $this->readProjectFile('packages/README.md');
        $changelog = $this->readProjectFile('CHANGELOG.md');

        foreach ([$pluginReadme, $packagesReadme, $changelog] as $content) {
            $this->assertMatchesPattern('/ComposerPluginDiscovery/i', $content);
            $this->assertMatchesPattern('/vendor\/composer\/installed\.json|installed\.json/i', $content);
            $this->assertMatchesPattern('/extra\.evolvephp\.plugin/i', $content);
            $this->assertMatchesPattern('/package name.*authoritative identifier|authoritative identifier.*package name/is', $content);
            $this->assertMatchesPattern('/application-controlled enablement|app-controlled enablement|evolve\.components\.enabled/i', $content);
            $this->assertMatchesPattern('/disabled.*inert|inert.*disabled/is', $content);
            $this->assertMatchesPattern('/does not.*instantiate|no entry-point construction|does not.*construct/is', $content);
            $this->assertMatchesPattern('/does not.*Composer 1|Composer 1.*not supported|Composer 2/i', $content);
            $this->assertMatchesPattern('/no recursive package scanning|does not recursively scan|installed\.json only/i', $content);
            $this->assertMatchesPattern('/no new Composer dependency|no dependency change|without adding Composer runtime/i', $content);
        }

        $this->assertMatchesPattern('/caller.*suppl.*explicit local.*installed\.json|explicit local.*installed\.json.*caller.*suppl/is', $pluginReadme);
        $this->assertMatchesPattern('/does not infer.*vendor.*project root.*current working directory.*environment configuration/is', $pluginReadme);
        $this->assertMatchesPattern('/at most one.*(?:discovered )?plugin/is', $pluginReadme);
        $this->assertMatchesPattern('/schema.*type.*name.*evolve_major.*entry_point/is', $pluginReadme);
        $this->assertMatchesPattern('/dependencies.*conflicts.*requires.*provides/is', $pluginReadme);
        $this->assertMatchesPattern('/required.*optional/is', $pluginReadme);
        $this->assertMatchesPattern('/exactly_one.*one_or_more/is', $pluginReadme);
        $this->assertMatchesPattern('/must not declare an `identifier` field|no identifier field/i', $pluginReadme);
        $this->assertDoesNotMatchPattern('/auto-enable plugins/i', $pluginReadme . "\n" . $packagesReadme . "\n" . $changelog);
    }

    public function testCoreReadmeDocumentsConsoleFoundationBoundary(): void
    {
        $content = $this->readProjectFile('packages/core/README.md');

        $this->assertMatchesPattern('/minimal runtime-neutral command foundation/i', $content);
        $this->assertMatchesPattern('/CommandRunner.*ExecutionOrchestrator.*CliCommand/is', $content);
        $this->assertMatchesPattern('/CommandInput.*raw ordered.*token/i', $content);
        $this->assertMatchesPattern('/CommandOutput.*runtime-neutral/i', $content);
        $this->assertMatchesPattern('/CommandResult.*exit status/i', $content);
        $this->assertMatchesPattern('/no shell executable|does not provide a shell executable/i', $content);
        $this->assertMatchesPattern('/Doctor.*generator.*deferred/is', $content);
    }

    public function testHttpPackageDeclaresPsr17ResponseFactoryWithoutConcretePsr7Implementation(): void
    {
        $httpManifest = $this->readJsonFile('packages/http/composer.json');

        $this->assertSame('^1.0', $httpManifest['require']['psr/http-factory'] ?? null);

        foreach ($this->concretePsr7Implementations() as $packageName) {
            $this->assertArrayNotHasKey(
                $packageName,
                $httpManifest['require'],
                'HTTP must not require a concrete PSR-7 implementation.',
            );
        }
    }

    public function testHttpReadmeDocumentsResponseEmitterAndRuntimeBoundaries(): void
    {
        $content = $this->readProjectFile('packages/http/README.md');

        $this->assertMatchesPattern('/psr\/http-factory/i', $content);
        $this->assertMatchesPattern('/PSR-17.*ResponseFactoryInterface|ResponseFactoryInterface.*PSR-17/is', $content);
        $this->assertMatchesPattern('/concrete PSR-7 implementation.*not bundled|not bundle.*concrete PSR-7 implementation/is', $content);
        $this->assertMatchesPattern('/ExecutionOutcomeResponseResolver/i', $content);
        $this->assertMatchesPattern('/after.*HttpKernel/is', $content);
        $this->assertMatchesPattern('/RouteNotFound.*404|404.*RouteNotFound/is', $content);
        $this->assertMatchesPattern('/MethodNotAllowed.*405|405.*MethodNotAllowed/is', $content);
        $this->assertMatchesPattern('/Allow/i', $content);
        $this->assertMatchesPattern('/Throwable.*500|500.*Throwable/is', $content);
        $this->assertMatchesPattern('/cleanup.*instrumentation.*reuse|reuse.*cleanup.*instrumentation/is', $content);
        $this->assertMatchesPattern('/ExecutionStartFailed.*runtime concern|runtime concern.*ExecutionStartFailed/is', $content);
        $this->assertMatchesPattern('/ReadinessCheck/i', $content);
        $this->assertMatchesPattern('/LivenessHandler/i', $content);
        $this->assertMatchesPattern('/ReadinessHandler/i', $content);
        $this->assertMatchesPattern('/not auto-routed|no automatic health routes|not automatically register/is', $content);
        $this->assertMatchesPattern('/empty.*bod/i', $content);
        $this->assertMatchesPattern('/false.*503|throwing.*503|503.*false|503.*throwing/is', $content);
        $this->assertMatchesPattern('/details.*not exposed|not expose.*details/is', $content);
        $this->assertMatchesPattern('/ResponseEmitter/i', $content);
        $this->assertMatchesPattern('/emit\s*\(\s*ResponseInterface\s+\$response\s*\)\s*:\s*void/i', $content);
        $this->assertMatchesPattern('/emitter.*receives.*response only|receives only.*response/i', $content);
        $this->assertMatchesPattern('/does not receive.*ExecutionOutcome|ExecutionOutcome.*does not receive/is', $content);
        $this->assertMatchesPattern('/HttpKernel.*ExecutionOutcome.*ExecutionOutcomeResponseResolver.*ResponseInterface.*ResponseEmitter/is', $content);
        $this->assertMatchesPattern('/no automatic emission|does not auto-emit|explicit emission/i', $content);
        $this->assertMatchesPattern('/HttpKernel.*does not.*auto-emit|does not.*auto-emit.*HttpKernel/i', $content);
        $this->assertMatchesPattern('/resolver.*does not.*auto-emit|does not.*auto-emit.*resolver/i', $content);
        $this->assertMatchesPattern('/runtime-specific implementations?.*deferred|deferred.*runtime-specific implementations?/i', $content);
        $this->assertMatchesPattern('/transmission failure.*deferred|deferred.*transmission failure/i', $content);
        $this->assertMatchesPattern('/SAPI.*output functions.*not provided|header.*output.*not provided/is', $content);
        $this->assertMatchesPattern('/quarantine.*recycle.*termination.*Runtime|Runtime.*quarantine.*recycle.*termination/is', $content);
    }

    public function testDevelopmentGuideDocumentsPsr17WithinPsrHttpMessageLayer(): void
    {
        $content = $this->readProjectFile('DEVELOPMENT.md');

        $this->assertMatchesPattern('/PsrHttpMessage/i', $content);
        $this->assertMatchesPattern('/PSR-7.*message interfaces/i', $content);
        $this->assertMatchesPattern('/PSR-17.*factory interfaces/i', $content);
        $this->assertMatchesPattern('/PsrHttpServer.*PSR-15/is', $content);
        $this->assertMatchesPattern('/psr\/http-factory/i', $content);
        $this->assertMatchesPattern('/Psr\\\\Http\\\\Message|Psr\\\Http\\\Message|Psr\\\\\\\\Http\\\\\\\\Message/i', $content);
        $this->assertMatchesPattern('/no new Deptrac.*layer|does not require.*new Deptrac/is', $content);
    }

    public function testChangelogRecordsPhase21PackageSkeletonPhase37ConsoleFoundationPhase41HttpFoundationPhase42RoutingPhase43RoutedDispatchPhase44HttpKernelPhase45ResponseHealthPhase46EmitterAndPhase51ComponentIdentity(): void
    {
        $content = $this->readProjectFile('CHANGELOG.md');

        $this->assertMatchesPattern('/##\s+\[?Unreleased\]?/i', $content);
        $this->assertMatchesPattern('/Phase 2\.1/i', $content);
        $this->assertMatchesPattern('/initial EvolvePHP 2 package skeleton/i', $content);
        $this->assertMatchesPattern('/Phase 3\.4/i', $content);
        $this->assertMatchesPattern('/execution-scope and reset foundation/i', $content);
        $this->assertMatchesPattern('/ResetParticipant/i', $content);
        $this->assertMatchesPattern('/Phase 3\.5/i', $content);
        $this->assertMatchesPattern('/runtime-neutral execution orchestration/i', $content);
        $this->assertMatchesPattern('/Phase 3\.6/i', $content);
        $this->assertMatchesPattern('/generic execution observations/i', $content);
        $this->assertMatchesPattern('/instrumentation-failure reporting/i', $content);
        $this->assertMatchesPattern('/Phase 3\.7/i', $content);
        $this->assertMatchesPattern('/runtime-neutral.*Command.*contract/i', $content);
        $this->assertMatchesPattern('/CommandRunner.*ExecutionOrchestrator/is', $content);
        $this->assertMatchesPattern('/CliCommand/i', $content);
        $this->assertMatchesPattern('/unknown-command dispatch boundary/i', $content);
        $this->assertMatchesPattern('/quarantine/i', $content);
        $this->assertMatchesPattern('/Phase 4\.1/i', $content);
        $this->assertMatchesPattern('/PSR.*HTTP.*interoperability/i', $content);
        $this->assertMatchesPattern('/MiddlewarePipeline/i', $content);
        $this->assertMatchesPattern('/Phase 4\.2/i', $content);
        $this->assertMatchesPattern('/routing foundation/i', $content);
        $this->assertMatchesPattern('/RouteMatcher/i', $content);
        $this->assertMatchesPattern('/Phase 4\.3/i', $content);
        $this->assertMatchesPattern('/routed handler dispatch/i', $content);
        $this->assertMatchesPattern('/RoutingRequestHandler/i', $content);
        $this->assertMatchesPattern('/RouteNotFound.*MethodNotAllowed|MethodNotAllowed.*RouteNotFound/i', $content);
        $this->assertMatchesPattern('/Phase 4\.4/i', $content);
        $this->assertMatchesPattern('/HTTP execution-kernel integration/i', $content);
        $this->assertMatchesPattern('/HttpKernel.*ExecutionOrchestrator|ExecutionOrchestrator.*HttpKernel/i', $content);
        $this->assertMatchesPattern('/ExecutionOutcome/i', $content);
        $this->assertMatchesPattern('/Phase 4\.5/i', $content);
        $this->assertMatchesPattern('/response\/error.*health foundation|health foundation.*response\/error/is', $content);
        $this->assertMatchesPattern('/ExecutionOutcomeResponseResolver/i', $content);
        $this->assertMatchesPattern('/ReadinessCheck|LivenessHandler|ReadinessHandler/i', $content);
        $this->assertMatchesPattern('/Phase 4\.6/i', $content);
        $this->assertMatchesPattern('/ResponseEmitter/i', $content);
        $this->assertMatchesPattern('/Phase 5\.1/i', $content);
        $this->assertMatchesPattern('/Component Identity Foundation/i', $content);
        $this->assertDoesNotMatchPattern('/reserved-but-rejected/i', $content);
    }

    /**
     * @return list<array{manifest: string, src: string, name: string, description: string, namespace: string, require: array<string, string>}>
     */
    private function packages(): array
    {
        return [
            [
                'manifest' => 'packages/contracts/composer.json',
                'src' => 'packages/contracts/src',
                'name' => 'evolvephp/contracts',
                'description' => 'Foundational public contracts for EvolvePHP 2.',
                'namespace' => 'Evolve\\Contracts\\',
                'require' => ['php' => '^8.4', 'psr/container' => '^1.1 || ^2.0'],
            ],
            [
                'manifest' => 'packages/database-contracts/composer.json',
                'src' => 'packages/database-contracts/src',
                'name' => 'evolvephp/database-contracts',
                'description' => 'Portable SQL database statement and transaction contracts for EvolvePHP 2.',
                'namespace' => 'Evolve\\Database\\Contracts\\',
                'require' => ['php' => '^8.4', 'evolvephp/contracts' => '^2.0'],
            ],
            [
                'manifest' => 'packages/database-pdo/composer.json',
                'src' => 'packages/database-pdo/src',
                'name' => 'evolvephp/database-pdo',
                'description' => 'PDO database adapter for EvolvePHP 2 database contracts.',
                'namespace' => 'Evolve\\Database\\Pdo\\',
                'require' => [
                    'php' => '^8.4',
                    'ext-pdo' => '*',
                    'evolvephp/contracts' => '^2.0',
                    'evolvephp/database-contracts' => '^2.0',
                ],
            ],
            [
                'manifest' => 'packages/cache-memory/composer.json',
                'src' => 'packages/cache-memory/src',
                'name' => 'evolvephp/cache-memory',
                'description' => 'In-memory PSR-16 cache implementation for EvolvePHP 2.',
                'namespace' => 'Evolve\\Cache\\Memory\\',
                'require' => [
                    'php' => '^8.4',
                    'psr/clock' => '^1.0',
                    'psr/simple-cache' => '^3.0',
                ],
                'provide' => ['psr/simple-cache-implementation' => '3.0'],
            ],
            [
                'manifest' => 'packages/session-contracts/composer.json',
                'src' => 'packages/session-contracts/src',
                'name' => 'evolvephp/session-contracts',
                'description' => 'Runtime-neutral session contracts for EvolvePHP 2.',
                'namespace' => 'Evolve\\Session\\Contracts\\',
                'require' => ['php' => '^8.4', 'evolvephp/contracts' => '^2.0'],
            ],
            [
                'manifest' => 'packages/lock-contracts/composer.json',
                'src' => 'packages/lock-contracts/src',
                'name' => 'evolvephp/lock-contracts',
                'description' => 'Runtime-neutral lock and lease contracts for EvolvePHP 2.',
                'namespace' => 'Evolve\\Lock\\Contracts\\',
                'require' => ['php' => '^8.4', 'evolvephp/contracts' => '^2.0'],
            ],
            [
                'manifest' => 'packages/queue-contracts/composer.json',
                'src' => 'packages/queue-contracts/src',
                'name' => 'evolvephp/queue-contracts',
                'description' => 'Runtime-neutral queue transport contracts for EvolvePHP 2.',
                'namespace' => 'Evolve\\Queue\\Contracts\\',
                'require' => ['php' => '^8.4', 'evolvephp/contracts' => '^2.0'],
            ],
            [
                'manifest' => 'packages/queue-memory/composer.json',
                'src' => 'packages/queue-memory/src',
                'name' => 'evolvephp/queue-memory',
                'description' => 'Object-local in-memory queue adapter for EvolvePHP 2.',
                'namespace' => 'Evolve\\Queue\\Memory\\',
                'require' => ['php' => '^8.4', 'evolvephp/queue-contracts' => '^2.0'],
            ],
            [
                'manifest' => 'packages/storage-contracts/composer.json',
                'src' => 'packages/storage-contracts/src',
                'name' => 'evolvephp/storage-contracts',
                'description' => 'Vendor-neutral object storage contracts for EvolvePHP 2.',
                'namespace' => 'Evolve\\Storage\\Contracts\\',
                'require' => ['php' => '^8.4', 'evolvephp/contracts' => '^2.0'],
            ],
            [
                'manifest' => 'packages/storage-local/composer.json',
                'src' => 'packages/storage-local/src',
                'name' => 'evolvephp/storage-local',
                'description' => 'Local filesystem adapter for EvolvePHP object storage contracts.',
                'namespace' => 'Evolve\\Storage\\Local\\',
                'require' => ['php' => '^8.4', 'evolvephp/storage-contracts' => '^2.0'],
            ],
            [
                'manifest' => 'packages/secret-contracts/composer.json',
                'src' => 'packages/secret-contracts/src',
                'name' => 'evolvephp/secret-contracts',
                'description' => 'Vendor-neutral secret resolution contracts for EvolvePHP 2.',
                'namespace' => 'Evolve\\Secret\\Contracts\\',
                'require' => ['php' => '^8.4', 'evolvephp/contracts' => '^2.0'],
            ],
            [
                'manifest' => 'packages/bridge-contracts/composer.json',
                'src' => 'packages/bridge-contracts/src',
                'name' => 'evolvephp/bridge-contracts',
                'description' => 'Generic transport-neutral Bridge contracts for EvolvePHP 2.',
                'namespace' => 'Evolve\\Bridge\\Contracts\\',
                'require' => ['php' => '^8.4', 'evolvephp/contracts' => '^2.0'],
            ],
            [
                'manifest' => 'packages/bridge-psr/composer.json',
                'src' => 'packages/bridge-psr/src',
                'name' => 'evolvephp/bridge-psr',
                'description' => 'Same-process PSR HTTP Bridge adapter foundation for EvolvePHP 2.',
                'namespace' => 'Evolve\\Bridge\\Psr\\',
                'require' => [
                    'php' => '^8.4',
                    'evolvephp/bridge-contracts' => '^2.0',
                    'evolvephp/core' => '^2.0',
                    'evolvephp/http' => '^2.0',
                    'psr/http-message' => '^1.1 || ^2.0',
                ],
            ],
            [
                'manifest' => 'packages/bridge-laravel/composer.json',
                'src' => 'packages/bridge-laravel/src',
                'name' => 'evolvephp/bridge-laravel',
                'description' => 'Laravel host Bridge adapter for embedded EvolvePHP 2 delegation.',
                'namespace' => 'Evolve\\Bridge\\Laravel\\',
                'require' => [
                    'php' => '^8.4',
                    'evolvephp/bridge-contracts' => '^2.0',
                    'evolvephp/bridge-psr' => '^2.0',
                    'illuminate/contracts' => '^13.0',
                    'illuminate/http' => '^13.0',
                    'psr/http-factory' => '^1.0',
                    'psr/http-message' => '^1.1 || ^2.0',
                ],
            ],
            [
                'manifest' => 'packages/bridge-symfony/composer.json',
                'src' => 'packages/bridge-symfony/src',
                'name' => 'evolvephp/bridge-symfony',
                'description' => 'Symfony host Bridge adapter for embedded EvolvePHP 2 delegation.',
                'namespace' => 'Evolve\\Bridge\\Symfony\\',
                'require' => [
                    'php' => '^8.4',
                    'evolvephp/bridge-contracts' => '^2.0',
                    'evolvephp/bridge-psr' => '^2.0',
                    'psr/http-factory' => '^1.0',
                    'psr/http-message' => '^1.1 || ^2.0',
                    'symfony/http-foundation' => '^8.1',
                    'symfony/security-core' => '^8.1',
                ],
            ],
            [
                'manifest' => 'packages/bridge-remote/composer.json',
                'src' => 'packages/bridge-remote/src',
                'name' => 'evolvephp/bridge-remote',
                'description' => 'Remote HTTP JSON Bridge protocol and PSR-15 server endpoint for EvolvePHP 2.',
                'namespace' => 'Evolve\\Bridge\\Remote\\',
                'require' => [
                    'php' => '^8.4',
                    'evolvephp/bridge-contracts' => '^2.0',
                    'evolvephp/bridge-psr' => '^2.0',
                    'psr/http-client' => '^1.0',
                    'psr/http-factory' => '^1.0',
                    'psr/http-message' => '^1.1 || ^2.0',
                    'psr/http-server-handler' => '^1.0',
                ],
            ],
            [
                'manifest' => 'packages/core/composer.json',
                'src' => 'packages/core/src',
                'name' => 'evolvephp/core',
                'description' => 'Application kernel and runtime-neutral orchestration for EvolvePHP 2.',
                'namespace' => 'Evolve\\Core\\',
                'require' => ['php' => '^8.4', 'evolvephp/contracts' => '^2.0', 'psr/container' => '^1.1 || ^2.0'],
            ],
            [
                'manifest' => 'packages/job/composer.json',
                'src' => 'packages/job/src',
                'name' => 'evolvephp/job',
                'description' => 'One-shot queue job execution runtime for EvolvePHP 2.',
                'namespace' => 'Evolve\\Job\\',
                'require' => ['php' => '^8.4', 'evolvephp/core' => '^2.0', 'evolvephp/queue-contracts' => '^2.0'],
            ],
            [
                'manifest' => 'packages/scheduler/composer.json',
                'src' => 'packages/scheduler/src',
                'name' => 'evolvephp/scheduler',
                'description' => 'One-tick scheduling runtime for EvolvePHP 2.',
                'namespace' => 'Evolve\\Scheduler\\',
                'require' => [
                    'php' => '^8.4',
                    'evolvephp/core' => '^2.0',
                    'evolvephp/lock-contracts' => '^2.0',
                    'evolvephp/queue-contracts' => '^2.0',
                    'psr/clock' => '^1.0',
                    'dragonmantank/cron-expression' => '^3.6',
                ],
            ],
            [
                'manifest' => 'packages/migration/composer.json',
                'src' => 'packages/migration/src',
                'name' => 'evolvephp/migration',
                'description' => 'Explicit one-shot migration runtime for EvolvePHP 2.',
                'namespace' => 'Evolve\\Migration\\',
                'require' => ['php' => '^8.4', 'evolvephp/contracts' => '^2.0', 'evolvephp/core' => '^2.0', 'evolvephp/database-contracts' => '^2.0', 'evolvephp/lock-contracts' => '^2.0'],
            ],
            [
                'manifest' => 'packages/view/composer.json',
                'src' => 'packages/view/src',
                'name' => 'evolvephp/view',
                'description' => 'Server-rendered view contracts and native PHP renderer for EvolvePHP 2.',
                'namespace' => 'Evolve\\View\\',
                'require' => ['php' => '^8.4'],
            ],
            [
                'manifest' => 'packages/view-twig/composer.json',
                'src' => 'packages/view-twig/src',
                'name' => 'evolvephp/view-twig',
                'description' => 'Optional Twig view renderer adapter for EvolvePHP 2.',
                'namespace' => 'Evolve\\View\\Twig\\',
                'require' => ['php' => '^8.4', 'evolvephp/view' => '^2.0', 'twig/twig' => '^3.30'],
            ],
            [
                'manifest' => 'packages/view-blade/composer.json',
                'src' => 'packages/view-blade/src',
                'name' => 'evolvephp/view-blade',
                'description' => 'Optional Blade view renderer adapter for EvolvePHP 2.',
                'namespace' => 'Evolve\\View\\Blade\\',
                'require' => ['php' => '^8.4', 'evolvephp/view' => '^2.0', 'illuminate/container' => '^13.0', 'illuminate/events' => '^13.0', 'illuminate/filesystem' => '^13.0', 'illuminate/view' => '^13.0'],
            ],
            [
                'manifest' => 'packages/i18n/composer.json',
                'src' => 'packages/i18n/src',
                'name' => 'evolvephp/i18n',
                'description' => 'Explicit localization policy, catalogs and formatting for EvolvePHP 2.',
                'namespace' => 'Evolve\\I18n\\',
                'require' => ['php' => '^8.4', 'evolvephp/core' => '^2.0'],
            ],
            [
                'manifest' => 'packages/insight/composer.json',
                'src' => 'packages/insight/src',
                'name' => 'evolvephp/insight',
                'description' => 'Local diagnostic capture, persistence, query and access-policy foundation for EvolvePHP 2.',
                'namespace' => 'Evolve\\Insight\\',
                'require' => ['php' => '^8.4', 'evolvephp/core' => '^2.0', 'evolvephp/database-contracts' => '^2.0', 'evolvephp/http' => '^2.0', 'evolvephp/i18n' => '^2.0', 'evolvephp/queue-contracts' => '^2.0', 'evolvephp/storage-contracts' => '^2.0', 'evolvephp/view' => '^2.0', 'psr/simple-cache' => '^3.0', 'psr/http-client' => '^1.0', 'psr/http-factory' => '^1.0', 'psr/http-message' => '^1.1 || ^2.0', 'psr/http-server-handler' => '^1.0', 'psr/http-server-middleware' => '^1.0'],
            ],
            [
                'manifest' => 'packages/observe/composer.json',
                'src' => 'packages/observe/src',
                'name' => 'evolvephp/observe',
                'description' => 'OpenTelemetry composition, execution, HTTP and infrastructure tracing, metrics, log correlation and bounded export-processing foundation for EvolvePHP 2.',
                'namespace' => 'Evolve\\Observe\\',
                'require' => [
                    'php' => '^8.4',
                    'evolvephp/core' => '^2.0',
                    'evolvephp/database-contracts' => '^2.0',
                    'evolvephp/http' => '^2.0',
                    'evolvephp/http-client' => '^2.0',
                    'evolvephp/job' => '^2.0',
                    'evolvephp/queue-contracts' => '^2.0',
                    'evolvephp/storage-contracts' => '^2.0',
                    'open-telemetry/api' => '^1.10',
                    'open-telemetry/sem-conv' => '^1.44',
                    'psr/http-client' => '^1.0',
                    'psr/http-message' => '^1.1 || ^2.0',
                    'psr/http-server-handler' => '^1.0',
                    'psr/http-server-middleware' => '^1.0',
                    'psr/simple-cache' => '^3.0',
                ],
                'suggest' => ['open-telemetry/sdk' => 'Allows applications to pass SDK resource and sampler objects into Observe composition values.'],
            ],
            [
                'manifest' => 'packages/mcp/composer.json',
                'src' => 'packages/mcp/src',
                'name' => 'evolvephp/mcp',
                'description' => 'Optional experimental MCP server, transport, component contribution and explicitly configured client foundation for EvolvePHP 2.',
                'namespace' => 'Evolve\\Mcp\\',
                'require' => ['php' => '^8.4', 'evolvephp/contracts' => '^2.0', 'evolvephp/core' => '^2.0', 'evolvephp/secret-contracts' => '^2.0', 'mcp/sdk' => '^0.9.0', 'psr/http-client' => '^1.0', 'psr/http-factory' => '^1.0', 'psr/http-message' => '^1.1 || ^2.0', 'psr/http-server-handler' => '^1.0'],
            ],
            [
                'manifest' => 'packages/ai/composer.json',
                'src' => 'packages/ai/src',
                'name' => 'evolvephp/ai',
                'description' => 'Optional experimental provider-neutral model invocation contracts for EvolvePHP 2.',
                'namespace' => 'Evolve\\Ai\\',
                'require' => ['php' => '^8.4'],
            ],
            [
                'manifest' => 'packages/dev-tools/composer.json',
                'src' => 'packages/dev-tools/src',
                'name' => 'evolvephp/dev-tools',
                'description' => 'Development-time generators and tooling for EvolvePHP 2 applications.',
                'namespace' => 'Evolve\\DevTools\\',
                'require' => [
                    'php' => '^8.4',
                    'ext-tokenizer' => '*',
                    'evolvephp/contracts' => '^2.0',
                    'evolvephp/core' => '^2.0',
                    'evolvephp/module' => '^2.0',
                    'evolvephp/plugin' => '^2.0',
                ],
            ],
            [
                'manifest' => 'packages/http/composer.json',
                'src' => 'packages/http/src',
                'name' => 'evolvephp/http',
                'description' => 'HTTP lifecycle, routing and middleware foundations for EvolvePHP 2.',
                'namespace' => 'Evolve\\Http\\',
                'require' => [
                    'php' => '^8.4',
                    'evolvephp/contracts' => '^2.0',
                    'evolvephp/core' => '^2.0',
                    'psr/http-factory' => '^1.0',
                    'psr/http-message' => '^1.1 || ^2.0',
                    'psr/http-server-handler' => '^1.0',
                    'psr/http-server-middleware' => '^1.0',
                ],
            ],
            [
                'manifest' => 'packages/http-client/composer.json',
                'src' => 'packages/http-client/src',
                'name' => 'evolvephp/http-client',
                'description' => 'PSR-18 outbound HTTP client composition foundation for EvolvePHP 2.',
                'namespace' => 'Evolve\\Http\\Client\\',
                'require' => [
                    'php' => '^8.4',
                    'psr/http-client' => '^1.0',
                    'psr/http-message' => '^1.1 || ^2.0',
                ],
            ],
            [
                'manifest' => 'packages/module/composer.json',
                'src' => 'packages/module/src',
                'name' => 'evolvephp/module',
                'description' => 'Application module SDK and lifecycle support for EvolvePHP 2.',
                'namespace' => 'Evolve\\Module\\',
                'require' => ['php' => '^8.4', 'evolvephp/contracts' => '^2.0'],
            ],
            [
                'manifest' => 'packages/audit-log/composer.json',
                'src' => 'packages/audit-log/src',
                'name' => 'evolvephp/audit-log',
                'description' => 'Explicit, tenant-scoped first-party audit log module for EvolvePHP 2.',
                'namespace' => 'Evolve\\AuditLog\\',
                'require' => [
                    'php' => '^8.4',
                    'evolvephp/contracts' => '^2.0',
                    'evolvephp/database-contracts' => '^2.0',
                    'evolvephp/i18n' => '^2.0',
                    'evolvephp/migration' => '^2.0',
                    'evolvephp/module' => '^2.0',
                    'psr/container' => '^1.1 || ^2.0',
                ],
            ],
            [
                'manifest' => 'packages/webhooks/composer.json',
                'src' => 'packages/webhooks/src',
                'name' => 'evolvephp/webhooks',
                'description' => 'Explicit tenant-scoped outbound webhook module for EvolvePHP 2.',
                'namespace' => 'Evolve\\Webhooks\\',
                'require' => [
                    'php' => '^8.4',
                    'evolvephp/contracts' => '^2.0',
                    'evolvephp/database-contracts' => '^2.0',
                    'evolvephp/i18n' => '^2.0',
                    'evolvephp/migration' => '^2.0',
                    'evolvephp/module' => '^2.0',
                    'evolvephp/secret-contracts' => '^2.0',
                    'psr/container' => '^1.1 || ^2.0',
                ],
            ],
            [
                'manifest' => 'packages/api-keys/composer.json',
                'src' => 'packages/api-keys/src',
                'name' => 'evolvephp/api-keys',
                'description' => 'Explicit first-party API key module for EvolvePHP 2.',
                'namespace' => 'Evolve\\ApiKeys\\',
                'require' => [
                    'php' => '^8.4',
                    'evolvephp/contracts' => '^2.0',
                    'evolvephp/database-contracts' => '^2.0',
                    'evolvephp/i18n' => '^2.0',
                    'evolvephp/migration' => '^2.0',
                    'evolvephp/module' => '^2.0',
                    'psr/container' => '^1.1 || ^2.0',
                ],
            ],
            [
                'manifest' => 'packages/plugin/composer.json',
                'src' => 'packages/plugin/src',
                'name' => 'evolvephp/plugin',
                'description' => 'Framework plugin SDK and lifecycle support for EvolvePHP 2.',
                'namespace' => 'Evolve\\Plugin\\',
                'require' => ['php' => '^8.4', 'evolvephp/contracts' => '^2.0'],
            ],
            [
                'manifest' => 'packages/testing/composer.json',
                'src' => 'packages/testing/src',
                'name' => 'evolvephp/testing',
                'description' => 'Testing utilities for EvolvePHP 2 packages and applications.',
                'namespace' => 'Evolve\\Testing\\',
                'require' => [
                    'php' => '^8.4',
                    'evolvephp/contracts' => '^2.0',
                    'evolvephp/core' => '^2.0',
                    'evolvephp/http' => '^2.0',
                    'evolvephp/module' => '^2.0',
                    'evolvephp/plugin' => '^2.0',
                    'evolvephp/view' => '^2.0',
                ],
            ],
        ];
    }

    /** @return array<string, list<string>> */
    private function acceptedPackageSourceInventories(): array
    {
        return [
            'packages/contracts/src' => [
                'Component/CapabilityCardinality.php',
                'Component/CapabilityIdentifier.php',
                'Component/CapabilityRequirement.php',
                'Component/ComponentBootContext.php',
                'Component/ComponentConflict.php',
                'Component/ComponentDefinition.php',
                'Component/ComponentDependency.php',
                'Component/ComponentDependencyKind.php',
                'Component/ComponentEntryPoint.php',
                'Component/ComponentGraphDeclaration.php',
                'Component/ComponentGraphRelations.php',
                'Component/ComponentIdentifier.php',
                'Component/ComponentType.php',
                'Component/Registration/ServiceDefinitionRegistrar.php',
                'Configuration/Configuration.php',
                'Configuration/ConfigurationValidator.php',
                'Exception/ConfigurationException.php',
                'Exception/EvolveException.php',
                'Exception/LifecycleException.php',
                'Execution/ResetParticipant.php',
                'Lifecycle/ApplicationLifecycle.php',
            ],
            'packages/database-contracts/src' => [
                'DatabaseConnection.php',
                'DatabaseFailureCategory.php',
                'DatabaseOperation.php',
                'DatabaseStatement.php',
                'Exception/DatabaseException.php',
            ],
            'packages/database-pdo/src' => [
                'Exception/PdoDatabaseException.php',
                'Internal/PdoFailureTranslator.php',
                'PdoDatabaseConnection.php',
            ],
            'packages/cache-memory/src' => [
                'Exception/InvalidCacheKeyException.php',
                'InMemoryCache.php',
                'Internal/SystemClock.php',
            ],
            'packages/session-contracts/src' => [
                'Session.php',
                'SessionAdapter.php',
                'SessionIdentifier.php',
            ],
            'packages/lock-contracts/src' => [
                'Exception/LockException.php',
                'Lease.php',
                'LeaseDuration.php',
                'LockKey.php',
                'LockProvider.php',
            ],
            'packages/queue-contracts/src' => [
                'Delivery.php',
                'Exception/QueueException.php',
                'MessageEnvelope.php',
                'QueueFailureCategory.php',
                'QueueName.php',
                'QueueOperation.php',
                'QueuePublisher.php',
                'QueueReceiver.php',
            ],
            'packages/queue-memory/src' => [
                'InMemoryQueue.php',
                'Internal/InMemoryDelivery.php',
            ],
            'packages/storage-contracts/src' => [
                'Exception/StorageException.php',
                'ObjectStorage.php',
                'ReadableObject.php',
                'StorageFailureCategory.php',
                'StorageKey.php',
                'StorageOperation.php',
            ],
            'packages/storage-local/src' => [
                'Internal/LocalFilesystemReadableObject.php',
                'Internal/LocalFilesystemStorageException.php',
                'LocalFilesystemStorage.php',
            ],
            'packages/secret-contracts/src' => [
                'Exception/SecretException.php',
                'SecretFailureCategory.php',
                'SecretName.php',
                'SecretResolver.php',
                'SecretValue.php',
            ],
            'packages/bridge-contracts/src' => [
                'BridgeContext.php',
                'BridgeError.php',
                'BridgeErrorKind.php',
                'BridgeRequest.php',
                'BridgeResponse.php',
                'Internal/TransportValueValidator.php',
            ],
            'packages/bridge-psr/src' => [
                'EmbeddedBridgeAdapter.php',
                'EmbeddedBridgeResult.php',
            ],
            'packages/bridge-laravel/src' => [
                'LaravelBridgeAdapter.php',
                'LaravelBridgeContextFactory.php',
                'LaravelBridgeResult.php',
            ],
            'packages/bridge-symfony/src' => [
                'SymfonyBridgeAdapter.php',
                'SymfonyBridgeContextFactory.php',
                'SymfonyBridgeResult.php',
            ],
            'packages/bridge-remote/src' => [
                'RemoteBridgeAuthenticator.php',
                'RemoteBridgeClient.php',
                'RemoteBridgeClientAuthenticator.php',
                'RemoteBridgeClientResult.php',
                'RemoteBridgeCodec.php',
                'RemoteBridgeInvocation.php',
                'RemoteBridgeProtocol.php',
                'RemoteBridgeResult.php',
                'RemoteBridgeServerHandler.php',
            ],
            'packages/core/src' => [
                'ApplicationKernel.php',
                'Component/CapabilityProviderSelection.php',
                'Component/ComponentBootstrapper.php',
                'Component/ComponentGraphResolver.php',
                'Component/Lifecycle/ComponentLifecycleBinding.php',
                'Component/Lifecycle/ComponentLifecycleCoordinator.php',
                'Component/Lifecycle/ComponentLifecycleFailure.php',
                'Component/Lifecycle/RestrictedComponentBootContext.php',
                'Component/Registration/ComponentRegistration.php',
                'Component/Registration/ComponentRegistrationCoordinator.php',
                'Component/Registration/RestrictedServiceDefinitionRegistrar.php',
                'Component/Registration/ServiceDefinitionContributionBuffer.php',
                'Component/ResolvedComponentGraph.php',
                'Configuration/ArrayConfiguration.php',
                'Console/Command.php',
                'Console/CommandInput.php',
                'Console/CommandOutput.php',
                'Console/CommandRegistry.php',
                'Console/CommandResult.php',
                'Console/CommandRunner.php',
                'Console/Runtime/CliApplication.php',
                'Console/Runtime/StreamCommandOutput.php',
                'Container/ExecutionScopeContainer.php',
                'Container/ServiceContainer.php',
                'Container/ServiceDefinition.php',
                'Container/ServiceLifetime.php',
                'Container/ServiceRegistry.php',
                'Doctor/Console/DoctorCommand.php',
                'Doctor/DoctorCheck.php',
                'Doctor/DoctorFinding.php',
                'Doctor/DoctorReport.php',
                'Doctor/DoctorRunner.php',
                'Doctor/DoctorStatus.php',
                'Doctor/Project/ComposerRequiredExtensionsCheck.php',
                'Doctor/Project/EnvironmentVariablesCheck.php',
                'Doctor/Project/WritablePathsCheck.php',
                'Doctor/Runtime/PhpExtensionCheck.php',
                'Doctor/Runtime/PhpVersionCheck.php',
                'Doctor/Security/Advisory.php',
                'Doctor/Security/AdvisoryCheck.php',
                'Doctor/Security/Classification.php',
                'Doctor/Security/Evidence.php',
                'Doctor/Security/ReportJson.php',
                'Exception/ActiveComponentConflict.php',
                'Exception/AmbiguousCapabilityProvider.php',
                'Exception/CommandNotFound.php',
                'Exception/ComponentDefinitionValidationFailed.php',
                'Exception/ComponentDependencyCycle.php',
                'Exception/ComponentEntryPointCreationFailed.php',
                'Exception/ComponentGraphResolutionFailed.php',
                'Exception/ComponentServiceRegistrationFailed.php',
                'Exception/ComponentShutdownFailed.php',
                'Exception/ComponentStartupFailed.php',
                'Exception/ConfigurationValidationFailed.php',
                'Exception/DuplicateComponentIdentifier.php',
                'Exception/ExecutionCleanupFailed.php',
                'Exception/ExecutionResetFailed.php',
                'Exception/ExecutionScopeClosed.php',
                'Exception/ExecutionScopeUnavailable.php',
                'Exception/ExecutionStartFailed.php',
                'Exception/InvalidCapabilityProviderSelection.php',
                'Exception/InvalidCommandDefinition.php',
                'Exception/InvalidConfiguration.php',
                'Exception/InvalidLifecycleTransition.php',
                'Exception/InvalidResetParticipant.php',
                'Exception/InvalidServiceDefinition.php',
                'Exception/MissingCapabilityProvider.php',
                'Exception/MissingComponentDependency.php',
                'Exception/ServiceNotFound.php',
                'Exception/ServiceRegistryFrozen.php',
                'Exception/ServiceResolutionFailed.php',
                'Execution/ExecutionContext.php',
                'Execution/ExecutionContextAttacher.php',
                'Execution/ExecutionContextAttachment.php',
                'Execution/ExecutionContextValues.php',
                'Execution/ExecutionIdentifier.php',
                'Execution/ExecutionKind.php',
                'Execution/ExecutionOrchestrator.php',
                'Execution/ExecutionOutcome.php',
                'Execution/ExecutionScope.php',
                'Execution/ProcessReuseDecision.php',
                'Execution/ResetCoordinator.php',
                'Instrumentation/InstrumentationFailure.php',
                'Instrumentation/Observation.php',
                'Instrumentation/ObservationDispatcher.php',
                'Instrumentation/ObservationOutcome.php',
                'Instrumentation/ObservationSink.php',
                'Instrumentation/ObservationType.php',
                'Lifecycle/ApplicationState.php',
            ],
            'packages/job/src' => [
                'JobExecutionContext.php',
                'JobRunOutcome.php',
                'JobRunner.php',
                'JobSettlementState.php',
            ],
            'packages/scheduler/src' => [
                'CatchUpPolicy.php',
                'CronSchedule.php',
                'OverlapProtection.php',
                'ScheduleContributor.php',
                'ScheduleDefinition.php',
                'ScheduleInvocationResult.php',
                'ScheduleRegistry.php',
                'ScheduledAction.php',
                'ScheduledActionKind.php',
                'ScheduledTaskRun.php',
                'SchedulerRunReport.php',
                'SchedulerRunner.php',
            ],
            'packages/migration/src' => [
                'AppliedMigration.php',
                'Console/MigrateCommand.php',
                'MigrationAction.php',
                'MigrationContributor.php',
                'MigrationDefinition.php',
                'MigrationHistoryStore.php',
                'MigrationIdentifier.php',
                'MigrationOwner.php',
                'MigrationPlan.php',
                'MigrationPlanEntry.php',
                'MigrationPlanStatus.php',
                'MigrationPlanner.php',
                'MigrationRegistry.php',
                'MigrationRunReport.php',
                'MigrationRunner.php',
                'MigrationTransactionMode.php',
            ],
            'packages/view/src' => [
                'Exception/InvalidViewName.php',
                'Exception/InvalidViewSource.php',
                'Exception/ViewNotFound.php',
                'Exception/ViewRenderFailed.php',
                'FilesystemViewPathResolver.php',
                'Native/Internal/RenderSession.php',
                'Native/NativePhpViewRenderer.php',
                'Native/NativeViewContext.php',
                'Native/TrustedHtml.php',
                'ViewName.php',
                'ViewPathResolver.php',
                'ViewRenderer.php',
                'ViewSource.php',
            ],
            'packages/view-twig/src' => [
                'TwigViewLoader.php',
                'TwigViewPathResolver.php',
                'TwigViewRenderer.php',
            ],
            'packages/view-blade/src' => [
                'BladeViewPathResolver.php',
                'BladeViewRenderer.php',
                'Exception/InvalidBladeCachePath.php',
                'Internal/BladeViewFinder.php',
            ],
            'packages/i18n/src' => [
                'ArrayMessageCatalog.php',
                'CatalogTranslator.php',
                'Exception/IntlUnavailable.php',
                'Exception/InvalidCatalog.php',
                'Exception/InvalidLocalizationPolicy.php',
                'Exception/InvalidMessageName.php',
                'Exception/InvalidMessageSource.php',
                'Exception/LocaleFormattingFailed.php',
                'Exception/MessageFormattingFailed.php',
                'Exception/MessageNotFound.php',
                'ExecutionLocalizationContextFactory.php',
                'FilesystemMessageCatalog.php',
                'IntlLocaleFormatter.php',
                'IntlMessageFormatter.php',
                'Locale.php',
                'LocaleFormatter.php',
                'LocalizationContext.php',
                'LocalizationPolicy.php',
                'MessageCatalog.php',
                'MessageFormatter.php',
                'MessageName.php',
                'MessageSource.php',
                'PlaceholderMessageFormatter.php',
                'Translator.php',
            ],
            'packages/insight/src' => [
                'Access/DiagnosticAccessDenied.php',
                'Access/DiagnosticAccessOperation.php',
                'Access/DiagnosticAccessPolicy.php',
                'Capture/DefaultDiagnosticRedactor.php',
                'Capture/DeterministicDiagnosticSampler.php',
                'Capture/DiagnosticAttribute.php',
                'Capture/DiagnosticCaptureFilter.php',
                'Capture/DiagnosticCapturePolicy.php',
                'Capture/DiagnosticDataClassification.php',
                'Capture/DiagnosticEntry.php',
                'Capture/DiagnosticEntrySink.php',
                'Capture/DiagnosticRedactor.php',
                'Dashboard/DashboardExposure.php',
                'Dashboard/DashboardHandler.php',
                'Dashboard/DashboardQueryParser.php',
                'Dashboard/DashboardRoutes.php',
                'DiagnosticBatch.php',
                'DiagnosticBatchCollector.php',
                'DiagnosticBatchSink.php',
                'DiagnosticPipeline.php',
                'Http/HttpServerDiagnosticMiddleware.php',
                'Http/HttpServerDiagnosticState.php',
                'Http/MatchedRouteDiagnosticMiddleware.php',
                'Infrastructure/CacheDiagnosticDecorator.php',
                'Infrastructure/DatabaseDiagnosticDecorator.php',
                'Infrastructure/DatabaseDiagnosticPolicy.php',
                'Infrastructure/DiagnosticDelivery.php',
                'Infrastructure/DiagnosticReadableObject.php',
                'Infrastructure/DiagnosticRecorder.php',
                'Infrastructure/ExecutionCorrelation.php',
                'Infrastructure/HttpClientDiagnosticDecorator.php',
                'Infrastructure/QueuePublisherDiagnosticDecorator.php',
                'Infrastructure/QueueReceiverDiagnosticDecorator.php',
                'Infrastructure/StorageDiagnosticDecorator.php',
                'Mcp/McpOperationDiagnostics.php',
                'Query/DiagnosticBatchPage.php',
                'Query/DiagnosticBatchQuery.php',
                'Query/DiagnosticBatchReader.php',
                'Query/DiagnosticBatchSummary.php',
                'Query/DiagnosticQueryCursorUnavailable.php',
                'Query/DiagnosticQueryService.php',
                'Storage/DiagnosticBatchProjector.php',
                'Storage/DiagnosticBatchSnapshot.php',
                'Storage/DiagnosticBatchSnapshotCodec.php',
                'Storage/DiagnosticBatchStore.php',
                'Storage/DiagnosticEntryAttributeSnapshot.php',
                'Storage/DiagnosticEntrySnapshot.php',
                'Storage/DiagnosticObservationSnapshot.php',
                'Storage/InMemoryDiagnosticBatchStore.php',
                'Storage/SqliteDiagnosticBatchStore.php',
                'Storage/StoringDiagnosticBatchSink.php',
                'Watcher/ExecutionLifecycleDiagnosticWatcher.php',
                'Watcher/ObservationDiagnosticWatcher.php',
            ],
            'packages/observe/src' => [
                'Cache/CacheInstrumentation.php',
                'Database/DatabaseConnectionInstrumentation.php',
                'EvolveSemanticConventions.php',
                'Exception/OpenTelemetryContextDetachFailed.php',
                'ExecutionMetricsInstrumentation.php',
                'ExecutionTraceInstrumentation.php',
                'Export/BatchExportConfiguration.php',
                'Export/ExportLifecycleResult.php',
                'Export/ExporterFailureTracker.php',
                'Export/OpenTelemetryExportLifecycle.php',
                'Export/OpenTelemetryExportProcessingFactory.php',
                'Http/HttpClientInstrumentation.php',
                'Http/HttpRouteSpanMiddleware.php',
                'Http/HttpServerMetricsInstrumentation.php',
                'Http/HttpServerTraceInstrumentation.php',
                'Http/Internal/HttpServerMetricState.php',
                'Http/Internal/HttpServerSpanState.php',
                'Http/Internal/PsrServerRequestPropagationGetter.php',
                'Logging/ExecutionLogCorrelationInstrumentation.php',
                'Logging/LogCorrelation.php',
                'Logging/LogCorrelationProvider.php',
                'Mcp/McpOperationInstrumentation.php',
                'MetricCardinalityPolicy.php',
                'ObserveConfiguration.php',
                'OpenTelemetryComposition.php',
                'OpenTelemetryCompositionFactory.php',
                'Queue/JobExecutionContextInstrumentation.php',
                'Queue/MessageEnvelopeTraceContext.php',
                'Queue/QueuePublisherInstrumentation.php',
                'Storage/ObjectStorageInstrumentation.php',
                'Storage/ReadableObjectInstrumentation.php',
            ],
            'packages/mcp/src' => [
                'Client/McpCapabilityCatalog.php',
                'Client/McpClientConfiguration.php',
                'Client/McpClientConnection.php',
                'Client/McpClientException.php',
                'Client/McpClientFactory.php',
                'Client/McpClientFailureCategory.php',
                'Client/McpHttpPolicyClient.php',
                'Client/ScopedMcpClient.php',
                'Contribution/Exception/McpContributionFailed.php',
                'Contribution/McpCapabilityRegistrar.php',
                'Contribution/McpComponentContribution.php',
                'Contribution/McpComponentContributionCoordinator.php',
                'Contribution/McpContributionBuffer.php',
                'Contribution/McpContributionCatalog.php',
                'Contribution/McpContributionServerComposer.php',
                'Contribution/RestrictedMcpCapabilityRegistrar.php',
                'Observability/McpOperation.php',
                'Observability/McpOperationDispatcher.php',
                'Observability/McpOperationSink.php',
                'Server/Exception/DuplicateMcpCapability.php',
                'Server/Exception/InvalidMcpCapability.php',
                'Server/Exception/McpServerFrozen.php',
                'Server/McpAuthorizedServerFactory.php',
                'Server/McpCapabilityExposure.php',
                'Server/McpCapabilityInvoker.php',
                'Server/McpCapabilityKind.php',
                'Server/McpCapabilityPolicy.php',
                'Server/McpPrincipal.php',
                'Server/McpPromptDefinition.php',
                'Server/McpResourceDefinition.php',
                'Server/McpSecurityAuditSink.php',
                'Server/McpServerBuilder.php',
                'Server/McpServerDefinition.php',
                'Server/McpToolDefinition.php',
                'Transport/McpHttpRequestHandler.php',
                'Transport/McpStdioCommand.php',
                'Transport/ScopedMcpCapabilityInvoker.php',
            ],
            'packages/ai/src' => [
                'CancellationSignal.php',
                'InvocationOptions.php',
                'ModelFailureCategory.php',
                'ModelInvocationException.php',
                'ModelMessage.php',
                'ModelProvider.php',
                'ModelRequest.php',
                'ModelResponse.php',
                'ModelRole.php',
                'TextPart.php',
                'ToolCall.php',
                'ToolDefinition.php',
                'ToolResultPart.php',
                'Usage.php',
            ],
            'packages/dev-tools/src' => [
                'Adoption/AdoptionPlan.php',
                'Adoption/DataMigrationState.php',
                'Adoption/DataOwnership.php',
                'Adoption/IntegrationMode.php',
                'Adoption/MigrationManifest.php',
                'Adoption/OwnershipSystem.php',
                'Adoption/RouteOwner.php',
                'Adoption/RouteOwnership.php',
                'Audit/AuditFinding.php',
                'Audit/AuditInspector.php',
                'Audit/AuditReport.php',
                'Audit/AuditRunner.php',
                'Audit/AuditSeverity.php',
                'Audit/Console/AuditCommand.php',
                'Audit/Presentation/AuditReportRenderer.php',
                'Audit/Project/ComposerLockInspector.php',
                'Audit/Project/ComposerProjectInspector.php',
                'Audit/Project/Internal/PhpSourceFileFinder.php',
                'Audit/Project/Internal/PhpSourceTokenScanner.php',
                'Audit/Project/PhpSourceCouplingInspector.php',
                'Audit/Project/PhpSourceStructureInspector.php',
                'Console/ComponentScaffoldGenerator.php',
                'Console/ModuleNewCommand.php',
                'Console/PluginNewCommand.php',
                'Database/DatabaseAdvice.php',
                'Database/DatabaseAdvisor.php',
                'Database/DatabaseCapability.php',
                'Database/DatabaseCatalog.php',
                'Database/DatabaseFamilyAssessment.php',
                'Database/DatabaseFamilyDefinition.php',
                'Database/DatabaseWorkloadProfile.php',
            ],
            'packages/http/src' => [
                'Exception/MethodNotAllowed.php',
                'Exception/RouteNotFound.php',
                'Health/LivenessHandler.php',
                'Health/ReadinessCheck.php',
                'Health/ReadinessHandler.php',
                'HttpKernel.php',
                'Middleware/Internal/MiddlewareDispatcher.php',
                'Middleware/MiddlewarePipeline.php',
                'Response/ExecutionOutcomeResponseResolver.php',
                'Response/ResponseEmitter.php',
                'Routing/Console/RouteListCommand.php',
                'Routing/Internal/RoutePattern.php',
                'Routing/Route.php',
                'Routing/RouteCollection.php',
                'Routing/RouteMatch.php',
                'Routing/RouteMatcher.php',
                'Routing/RoutingRequestHandler.php',
            ],
            'packages/http-client/src' => [
                'ClientMiddleware.php',
                'Internal/MiddlewareNextClient.php',
                'MiddlewareClient.php',
            ],
            'packages/module/src' => [
                'Exception/IncompatibleModuleDescriptor.php',
                'Module.php',
                'ModuleCompatibilityValidator.php',
                'ModuleDefinition.php',
                'ModuleDescriptor.php',
            ],
            'packages/audit-log/src' => [
                'AuditAccessPolicy.php',
                'AuditEvent.php',
                'AuditEventLabel.php',
                'AuditLog.php',
                'AuditLogMigrationContributor.php',
                'AuditLogModule.php',
                'AuditReadRequest.php',
                'AuditRetentionRequest.php',
                'AuditStore.php',
                'Exception/DuplicateAuditEvent.php',
                'Exception/UnauthorizedAuditAccess.php',
                'RedactionPolicy.php',
                'SqlAuditStore.php',
            ],
            'packages/webhooks/src' => [
                'DeliveryAttempt.php',
                'DeliveryResult.php',
                'DeliveryWork.php',
                'DestinationPolicy.php',
                'KeyProvider.php',
                'ReplayStore.php',
                'ResponsePolicy.php',
                'SecretKeyProvider.php',
                'Signature.php',
                'SqlWebhookStore.php',
                'TrustedTransport.php',
                'Verifier.php',
                'WebhookAccessPolicy.php',
                'WebhookDiagnosticLabel.php',
                'WebhookEvent.php',
                'WebhookSubscription.php',
                'Webhooks.php',
                'WebhooksMigrationContributor.php',
                'WebhooksModule.php',
            ],
            'packages/api-keys/src' => [
                'ApiKeyAccessPolicy.php',
                'ApiKeyDiagnosticLabel.php',
                'ApiKeyIssueRequest.php',
                'ApiKeyRecord.php',
                'ApiKeyStore.php',
                'ApiKeyVerificationRequest.php',
                'ApiKeyVerificationResult.php',
                'ApiKeys.php',
                'ApiKeysMigrationContributor.php',
                'ApiKeysModule.php',
                'Exception/InvalidApiKey.php',
                'Exception/UnauthorizedApiKeyOperation.php',
                'IssuedApiKey.php',
                'SqlApiKeyStore.php',
            ],
            'packages/plugin/src' => [
                'Discovery/ComposerPluginDiscovery.php',
                'Exception/ComposerPluginDiscoveryFailed.php',
                'Exception/ComposerPluginMetadataUnavailable.php',
                'Exception/DuplicateComposerPluginIdentifier.php',
                'Exception/IncompatiblePluginDescriptor.php',
                'Exception/MalformedComposerPluginMetadata.php',
                'Plugin.php',
                'PluginCompatibilityValidator.php',
                'PluginDefinition.php',
                'PluginDescriptor.php',
            ],
            'packages/testing/src' => [
                'Component/ComponentDefinitionFixture.php',
                'Component/ComponentEntryPointFixture.php',
                'Console/RecordingCommandOutput.php',
                'View/RecordedViewRender.php',
                'View/RecordingViewRenderer.php',
            ],
        ];
    }

    /** @return list<string> */
    private function concretePsr7Implementations(): array
    {
        return [
            'guzzlehttp/psr7',
            'laminas/laminas-diactoros',
            'nyholm/psr7',
            'slim/psr7',
            'symfony/psr-http-message-bridge',
        ];
    }

    private function projectPath(string $path): string
    {
        return $this->root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $path);
    }

    /** @return string|false */
    private function readProjectFile(string $path): string|false
    {
        $fullPath = $this->projectPath($path);
        $this->assertFileExists($fullPath, $path . ' should exist before it is read.');

        return file_get_contents($fullPath);
    }

    /**
     * @return array{
     *     name: string,
     *     description: string,
     *     type: string,
     *     license: string,
     *     require: array<string, string>,
     *     autoload: array{psr-4?: array<string, string>},
     *     suggest?: array<string, string>,
     *     provide?: array<string, string>,
     *     config?: array{platform?: array{php?: string}}
     * }
     */
    private function readJsonFile(string $path): array
    {
        $content = $this->readProjectFile($path);
        $json = json_decode($content, true);

        $this->assertSame(JSON_ERROR_NONE, json_last_error(), $path . ' should contain valid JSON: ' . json_last_error_msg());
        $this->assertIsArray($json, $path . ' should decode to a JSON object.');

        return $json;
    }

    /** @return list<string> */
    private function phpFilesUnderSource(string $directory): array
    {
        $files = [];
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
        );

        foreach ($iterator as $file) {
            if ($file->isFile() && strtolower($file->getExtension()) === 'php') {
                $relativePath = substr($file->getPathname(), strlen($directory) + 1);
                $files[] = str_replace('\\', '/', $relativePath);
            }
        }

        sort($files);

        return $files;
    }

    /** @param array<string, list<string>> $graph */
    private function assertPackageGraphIsAcyclic(array $graph): void
    {
        $visiting = [];
        $visited = [];

        foreach (array_keys($graph) as $packageName) {
            $this->visitPackage($packageName, $graph, $visiting, $visited, []);
        }
    }

    /**
     * @param array<string, list<string>> $graph
     * @param array<string, true> $visiting
     * @param array<string, true> $visited
     * @param list<string> $path
     */
    private function visitPackage(string $packageName, array $graph, array &$visiting, array &$visited, array $path): void
    {
        if (isset($visited[$packageName])) {
            return;
        }

        $this->assertArrayNotHasKey(
            $packageName,
            $visiting,
            'Package dependency graph must be acyclic; cycle detected: ' . implode(' -> ', array_merge($path, [$packageName])),
        );

        $visiting[$packageName] = true;
        $path[] = $packageName;

        foreach ($graph[$packageName] as $dependency) {
            if (isset($graph[$dependency])) {
                $this->visitPackage($dependency, $graph, $visiting, $visited, $path);
            }
        }

        unset($visiting[$packageName]);
        $visited[$packageName] = true;
    }

    private function assertMatchesPattern(string $pattern, string|false $content): void
    {
        $this->assertSame(1, preg_match($pattern, $content), 'Failed asserting that content matches ' . $pattern);
    }

    private function assertDoesNotMatchPattern(string $pattern, string|false $content): void
    {
        $this->assertSame(0, preg_match($pattern, $content), 'Failed asserting that content does not match ' . $pattern);
    }
}
