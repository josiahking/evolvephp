<?php

use PHPUnit\Framework\TestCase;

final class EvolvePhp2ReadmeAndMetadataConsistencyTest extends TestCase
{
    private $root;

    protected function setUp(): void
    {
        $this->root = dirname(__DIR__, 2);
    }

    public function testMcpReadmeDescribesFailClosedRemoteSecurityAndTransportLimits(): void
    {
        $content = $this->readProjectFile('packages/mcp/README.md');
        $this->assertStringContainsString('McpAuthorizedServerFactory', $content);
        $this->assertStringContainsString('McpPrincipal', $content);
        $this->assertStringContainsString('McpCapabilityPolicy', $content);
        $this->assertStringContainsString('McpSecurityAuditSink', $content);
        $this->assertStringContainsString('Legacy boolean authorization, including true, is denied', $content);
        $this->assertStringContainsString('actual connected-IP and DNS-rebinding policy', $content);
        $this->assertStringContainsString('post-serialization limit does not bound peak service memory', $content);
        $this->assertStringContainsString('Linux PHP only', $content);
        $this->assertStringNotContainsString('authorization callback must return the boolean', $content);
    }

    public function testTrackedReadmeInventoryIsTheExpectedCanonicalSet(): void
    {
        $this->assertSame(
            [
                'DEVELOPMENT.md',
                'README.md',
                'benchmarks/README.md',
                'benchmarks/results/README.md',
                'compat/legacy-http-client/README.md',
                'docs/rfcs/README.md',
                'examples/modular-ordering/README.md',
                'packages/README.md',
            'packages/ai/README.md',
                'packages/api-keys/README.md',
                'packages/audit-log/README.md',
                'packages/bridge-contracts/README.md',
                'packages/bridge-laravel/README.md',
                'packages/bridge-psr/README.md',
                'packages/bridge-remote/README.md',
                'packages/bridge-symfony/README.md',
                'packages/cache-memory/README.md',
                'packages/contracts/README.md',
                'packages/core/README.md',
                'packages/database-contracts/README.md',
                'packages/database-pdo/README.md',
                'packages/dev-tools/README.md',
                'packages/http-client/README.md',
                'packages/http/README.md',
                'packages/i18n/README.md',
                'packages/insight/README.md',
                'packages/job/README.md',
                'packages/lock-contracts/README.md',
                'packages/mcp/README.md',
                'packages/migration/README.md',
                'packages/module/README.md',
                'packages/observe/README.md',
                'packages/plugin/README.md',
                'packages/queue-contracts/README.md',
                'packages/queue-memory/README.md',
                'packages/scheduler/README.md',
                'packages/secret-contracts/README.md',
                'packages/session-contracts/README.md',
                'packages/storage-contracts/README.md',
                'packages/storage-local/README.md',
                'packages/testing/README.md',
                'packages/view-blade/README.md',
                'packages/view-twig/README.md',
                'packages/view/README.md',
                'packages/webhooks/README.md',
                'skeleton/README.md',
                'website/README.md',
            ],
            $this->trackedReadmes(),
        );
    }

    public function testObserveGuideIsLinkedFromPublicEntrypoints(): void
    {
        $root = $this->readProjectFile('README.md');
        $package = $this->readProjectFile('packages/observe/README.md');
        $guide = $this->readProjectFile('docs/alpha/observe.md');

        $this->assertStringContainsString('[Observe operations](docs/alpha/observe.md)', $root);
        $this->assertStringContainsString('[Observe operations](../../docs/alpha/observe.md)', $package);
        $this->assertStringContainsString('application-owned', $guide);
        $this->assertStringContainsString('sensitive', $guide);
        $this->assertDoesNotMatchPattern($this->roadmapIdentifierPattern(), $guide);
    }
    public function testRootReadmeIdentifiesEvolvePhp2BranchAndLegacyMasterLine(): void
    {
        $content = $this->readProjectFile('README.md');

        $this->assertMatchesPattern('/2\.x.*EvolvePHP 2|EvolvePHP 2.*2\.x/is', $content);
        $this->assertMatchesPattern('/master.*EvolvePHP 1|EvolvePHP 1.*master/is', $content);
        $this->assertMatchesPattern('/not an in-place refactor/i', $content);
        $this->assertMatchesPattern('/package.*root.*quality|quality.*root.*package/is', $content);
        $this->assertMatchesPattern('/runtime framework implementation.*not yet complete|not yet complete.*runtime framework implementation/is', $content);
        $this->assertMatchesPattern('/original 34.*Beta distributions|Beta distributions.*original 34/is', $content);
    }

    public function testRootReadmeDocumentsPhp84BaselineAndPhp85CiEvidence(): void
    {
        $content = $this->readProjectFile('README.md');

        $this->assertMatchesPattern('/requires PHP 8\.4|PHP 8\.4.*required/i', $content);
        $this->assertMatchesPattern('/PHP baseline:\s*PHP 8\.4|PHP 8\.4.*baseline/i', $content);
        $this->assertMatchesPattern('/GitHub Actions.*(?:PHP 8\.4.*PHP 8\.5|PHP 8\.5.*PHP 8\.4)|(?:PHP 8\.4.*PHP 8\.5|PHP 8\.5.*PHP 8\.4).*GitHub Actions/i', $content);
        $this->assertMatchesPattern('/ quality pipeline|quality pipeline.*root/i', $content);
        $this->assertMatchesPattern('/current.*(?:root|tooling|package foundation)|(?:root|tooling|package foundation).*current/i', $content);
        $this->assertMatchesPattern('/runtime framework implementation.*not yet complete|not yet complete.*runtime framework implementation/i', $content);
        $this->assertDoesNotMatchPattern('/PHP 8\.5.*pending|pending.*PHP 8\.5|Do not claim PHP 8\.5/i', $content);
        $this->assertDoesNotMatchPattern('/production[- ]ready\s+framework|runtime framework supports PHP 8\.5|all runtime.*PHP 8\.5/i', $content);
    }

    public function testRootReadmeUsesRootSetupAndAvoidsLegacySetupAsEvolvePhp2Setup(): void
    {
        $content = $this->readProjectFile('README.md');

        $this->assertStringContainsString('git switch 2.x', $content);
        $this->assertStringContainsString('composer install', $content);
        $this->assertStringContainsString('composer quality', $content);
        $this->assertStringNotContainsString('php -S localhost:8800', $content);
        $this->assertDoesNotMatchPattern('/Review and update.*configs\//is', $content);
        $this->assertDoesNotMatchPattern('/route\.php.*dispatch|dispatch.*route\.php/is', $content);
    }

    public function testRootComposerMetadataUsesApprovedProfessionalValues(): void
    {
        $manifest = $this->readJsonFile('composer.json');
        $misspelledKeyword = 'elvovephp' . ' framework';

        $this->assertSame(
            'A modernization-first PHP framework for building modular applications and evolving existing PHP systems without a full rewrite.',
            $manifest['description'],
        );
        $this->assertContains('evolvephp framework', $manifest['keywords']);
        $this->assertNotContains($misspelledKeyword, $manifest['keywords']);
        $this->assertSame('EvolvePHP Community', $manifest['authors'][1]['name']);
    }

    public function testDevelopmentGuideOwnsInstallUpdateAndQualityToolingPolicy(): void
    {
        $content = $this->readProjectFile('DEVELOPMENT.md');

        $this->assertStringContainsString('composer install', $content);
        $this->assertStringContainsString('composer update', $content);
        $this->assertMatchesPattern('/install.*normal|normal.*install/is', $content);
        $this->assertMatchesPattern('/update.*intentional|intentional.*update/is', $content);
        $this->assertMatchesPattern('/update.*changes dependency resolution|changes dependency resolution.*update/is', $content);

        foreach (['validate', 'test', 'analyse', 'architecture', 'style:check', 'style:fix', 'quality'] as $script) {
            $this->assertStringContainsString('composer ' . $script, $content);
        }

        foreach (['test:contracts', 'test:database-contracts', 'test:database-pdo', 'test:session-contracts', 'test:lock-contracts', 'test:queue-contracts', 'test:queue-memory', 'test:storage-contracts', 'test:storage-local', 'test:secret-contracts', 'test:bridge-contracts', 'test:bridge-psr', 'test:bridge-laravel', 'test:bridge-symfony', 'test:bridge-remote', 'test:core', 'test:job', 'test:scheduler', 'test:migration', 'test:insight', 'test:observe', 'test:mcp', 'test:ai', 'test:dev-tools', 'test:http', 'test:http-client', 'test:module', 'test:plugin', 'test:testing'] as $script) {
            $this->assertStringContainsString('composer ' . $script, $content);
        }
    }

    public function testCanonicalReadmesAvoidMachinePathsAndTemporaryProbeHistory(): void
    {
        foreach ($this->trackedReadmes() as $path) {
            $content = $this->readProjectFile($path);

            $this->assertStringNotContainsString('D:\\php-84\\php.exe', $content, $path);
            $this->assertDoesNotMatchPattern('/temporary forbidden-edge probe/i', $content);
        }
    }

    public function testCanonicalLiveDocumentationAvoidsInternalRoadmapAndPrivateAutomationWording(): void
    {
        foreach ($this->canonicalLiveDocumentationFiles() as $path) {
            $content = $this->readProjectFile($path);

            $this->assertDoesNotMatchPattern($this->roadmapIdentifierPattern(), $content);
            $this->assertDoesNotMatchPattern('/\b(?:Codex|ChatGPT)\b/i', $content);
            $this->assertDoesNotMatchPattern('/\bNotion\b.*(?:workflow|page|project|task|acceptance)|(?:workflow|page|project|task|acceptance).*?\bNotion\b/i', $content);
            $this->assertDoesNotMatchPattern('/assistant review/i', $content);
            $this->assertDoesNotMatchPattern('/usage limit/i', $content);
            $this->assertDoesNotMatchPattern('/AI-generated/i', $content);
            $this->assertDoesNotMatchPattern('/AUDIT ACCEPTED|ASSISTANT REVIEW|LOCAL \/ PRE-COMMIT|COMMITTED-REF GATE|PR MERGE GATE|FULLY ACCEPTED/i', $content);
            $this->assertDoesNotMatchPattern('/(?:tool|assistant|automation)\s+credits?|credits?\s+(?:for|on|remaining|used by)\s+(?:tool|assistant|automation)/i', $content);
        }
    }

    public function testCanonicalRoadmapGuardrailRecognizesInternalIdentifierForms(): void
    {
        foreach ([
            'Phase 2',
            'Phase 5.6B',
            'Phase 6.5B1',
            'Phase 6.5C2',
        ] as $roadmapIdentifier) {
            $this->assertMatchesPattern($this->anchoredRoadmapIdentifierPattern(), $roadmapIdentifier);
        }

        foreach ([
            'registration phase',
            'boot phase',
        ] as $technicalPhrase) {
            $this->assertDoesNotMatchPattern($this->roadmapIdentifierPattern(), $technicalPhrase);
        }
    }

    public function testAgentsGuideIsPublicNeutralAutomationGuidance(): void
    {
        $content = $this->readProjectFile('AGENTS.md');

        $this->assertMatchesPattern('/# Automation and Contribution Guide/i', $content);
        $this->assertMatchesPattern('/automation tools|coding assistants/i', $content);
        $this->assertMatchesPattern('/contributors/i', $content);
        $this->assertMatchesPattern('/repository work/i', $content);
        $this->assertMatchesPattern('/RED -> GREEN -> REFACTOR/', $content);
    }

    public function testPackagesReadmeLinksToDevelopmentGuideAndDoesNotOwnDetailedDeptracPolicy(): void
    {
        $content = $this->readProjectFile('packages/README.md');

        $this->assertStringContainsString('DEVELOPMENT.md', $content);
        $this->assertStringContainsString('Mcp -> Contracts, Core, SecretContracts, McpSdk, PsrHttpClient, PsrHttpMessage, PsrHttpServer', $content);
        $this->assertDoesNotMatchPattern('/Contracts\s*->\s*\.\.\/packages\/contracts\/src\/\.\*\s*->\s*Evolve\\\\Contracts\\\\/', $content);
        $this->assertDoesNotMatchPattern('/Phase 2\.[0-9].*(?:adds|now provides|creates|verifies)/i', $content);
        $this->assertDoesNotMatchPattern('/Before Phase 2\.3/i', $content);
    }

    public function testCoreReadmeDocumentsRuntimeFoundationCapabilities(): void
    {
        $content = $this->readProjectFile('packages/core/README.md');

        $this->assertMatchesPattern(
            '/`Evolve\\\\Core\\\\ApplicationKernel`.*lifecycle implementation|lifecycle implementation.*`Evolve\\\\Core\\\\ApplicationKernel`/i',
            $content,
        );

        $this->assertMatchesPattern(
            '/runtime foundation.*boot-time configuration validation.*service-registry freezing.*explicit execution scopes.*runtime-neutral execution orchestration/is',
            $content,
        );
    }

    public function testDevelopmentGuideOwnsCompleteArchitectureMatrix(): void
    {
        $content = $this->readProjectFile('DEVELOPMENT.md');

        foreach ($this->expectedArchitectureMatrixLines() as $line) {
            $this->assertStringContainsString($line, $content);
        }
    }

    public function testReadmesHaveNoDuplicateHeadings(): void
    {
        foreach ($this->trackedReadmes() as $path) {
            $headings = $this->markdownHeadings($this->readProjectFile($path));
            $duplicates = array_unique(array_diff_assoc($headings, array_unique($headings)));

            $this->assertSame([], array_values($duplicates), $path . ' contains duplicate headings.');
        }
    }

    public function testRfcReadmeIndexContainsEachAcceptedRfcExactlyOnce(): void
    {
        $content = $this->readProjectFile('docs/rfcs/README.md');
        $trackedFiles = $this->trackedFiles();

        for ($number = 1; $number <= 7; $number++) {
            $rfcNumber = sprintf('%04d', $number);
            $pattern = '/^- \[RFC ' . $rfcNumber . ':[^\]]+\]\(([^)]+)\) - Accepted$/m';

            $this->assertSame(1, preg_match_all($pattern, $content, $matches), 'RFC ' . $rfcNumber . ' must appear exactly once as an accepted index entry.');
            $linkedPath = 'docs/rfcs/' . $matches[1][0];

            $this->assertContains($linkedPath, $trackedFiles, $linkedPath . ' must be tracked.');
        }
    }

    public function testRfcReadmeDoesNotContainStaleAcceptedRfcNarration(): void
    {
        $content = $this->readProjectFile('docs/rfcs/README.md');
        $afterIndex = $this->markdownSection($content, 'Index');

        $this->assertDoesNotMatchPattern('/RFC 000[1-7] will define/i', $content);
        $this->assertDoesNotMatchPattern('/RFC 000[1-7] (?:defines|will define)/i', $afterIndex);
        $this->assertDoesNotMatchPattern('/RFC 0004 defines application\/module\/plugin lifecycle/i', $content);
        $this->assertDoesNotMatchPattern('/RFC 0005 defines execution scope, reset and context isolation/i', $content);
        $this->assertDoesNotMatchPattern('/RFC 0006 defines Bridge integration/i', $content);
        $this->assertDoesNotMatchPattern('/RFC 0007 defines Insight, generic instrumentation and OpenTelemetry architecture/i', $content);
    }

    public function testRelativeReadmeLinksPointToTrackedFiles(): void
    {
        $trackedFiles = $this->trackedFiles();

        foreach ($this->trackedReadmes() as $path) {
            $content = $this->readProjectFile($path);
            preg_match_all('/\[[^\]]+\]\(([^)]+)\)/', $content, $matches);

            foreach ($matches[1] as $target) {
                if ($this->isExternalLink($target)) {
                    continue;
                }

                $targetPath = preg_replace('/#.*/', '', $target);

                if ($targetPath === '') {
                    continue;
                }

                $resolved = $this->normalizeRelativePath(dirname(str_replace('\\', '/', $path)), $targetPath);

                $this->assertContains($resolved, $trackedFiles, $path . ' links to untracked file ' . $target . '.');
            }
        }
    }

    public function testInsightDashboardDocumentationMatchesExplicitNativeComposition(): void
    {
        $insight = $this->readProjectFile('packages/insight/README.md');
        $packages = $this->readProjectFile('packages/README.md');
        $development = $this->readProjectFile('DEVELOPMENT.md');

        foreach ([
            'DashboardRoutes::native',
            'DashboardExposure::localDevelopment',
            'DashboardExposure::productionAuthorized',
            'DiagnosticQueryService',
            'page_size',
            'cursor',
            'ViewRenderer',
            'LocalizationContext',
            'no-store',
        ] as $claim) {
            $this->assertStringContainsString($claim, $insight);
        }
        $this->assertStringContainsString('native PHP dashboard', $packages);
        $this->assertStringContainsString('DashboardRoutes::native', $development);
        $this->assertDoesNotMatchPattern('/does not provide dashboards|dashboard functionality.*deferred/i', $packages);
        $this->assertDoesNotMatchPattern('/does not install a default policy, routes, UI, dashboard rendering/i', $development);
    }

    public function testInsightOperationsGuideKeepsCompositionAndSafetyBoundariesVisible(): void
    {
        $guide = $this->readProjectFile('docs/alpha/insight.md');
        $root = $this->readProjectFile('README.md');
        $package = $this->readProjectFile('packages/insight/README.md');

        foreach ([
            'DiagnosticPipeline::storing',
            'DiagnosticCapturePolicy',
            'SqliteDiagnosticBatchStore',
            'DiagnosticQueryService',
            'DiagnosticAccessPolicy',
            'DashboardRoutes::native',
            'DashboardExposure::localDevelopment',
            'DashboardExposure::productionAuthorized',
            'ExecutionCorrelation',
            'dropped diagnostic entries',
            'caller-owned',
            'count-bounded',
            'Evolve Observe',
            'OpenTelemetry',
        ] as $claim) {
            $this->assertStringContainsString($claim, $guide);
        }

        $this->assertStringContainsString('dashboard access auditing is deferred', strtolower($guide));
        $this->assertStringContainsString('separate from business storage', strtolower($guide));
        $this->assertStringContainsString('not automatically', strtolower($guide));
        $this->assertStringContainsString('no live connection remains', strtolower($guide));
        $this->assertStringContainsString('remote or non-local access', strtolower($guide));
        $this->assertStringNotContainsString('close it', strtolower($guide));
        $this->assertStringNotContainsString('any deployed route', strtolower($guide));
        $this->assertStringContainsString('[Insight operations](docs/alpha/insight.md)', $root);
        $this->assertStringContainsString('[Insight operations](../../docs/alpha/insight.md)', $package);
    }

    private function expectedArchitectureMatrixLines()
    {
        return [
            'Contracts -> none',
            'DatabaseContracts -> Contracts',
            'DatabasePdo -> Contracts, DatabaseContracts',
            'SessionContracts -> Contracts',
            'LockContracts -> Contracts',
            'BridgeContracts -> Contracts',
            'BridgePsr -> BridgeContracts, Core, Http',
            'BridgeLaravel -> BridgeContracts, BridgePsr, PsrHttpMessage, LaravelHost',
            'BridgeSymfony -> BridgeContracts, BridgePsr, PsrHttpMessage, SymfonyHost',
            'Core      -> Contracts',
            'Insight   -> Core, DatabaseContracts, Http, View, I18n, QueueContracts, StorageContracts, PsrSimpleCache, PsrHttpClient, PsrHttpMessage, PsrHttpServer',
            'Observe   -> Core, DatabaseContracts, Http, HttpClient, Job, QueueContracts, StorageContracts, OpenTelemetryApi, OpenTelemetrySdk, OpenTelemetrySemConv, PsrHttpClient, PsrHttpMessage, PsrHttpServer, PsrSimpleCache',
            'Mcp       -> Contracts, Core, SecretContracts, McpSdk, PsrHttpClient, PsrHttpMessage, PsrHttpServer',
            'DevTools  -> Contracts, Core, Module, Plugin',
            'Http      -> Contracts, Core',
            'Module    -> Contracts',
            'Plugin    -> Contracts',
            'Testing   -> Contracts, Core, Http, Module, Plugin',
        ];
    }

    private function canonicalLiveDocumentationFiles()
    {
        return [
            'AGENTS.md',
            'README.md',
            'DEVELOPMENT.md',
            'docs/alpha/insight.md',
            'docs/alpha/observe.md',
            'packages/README.md',
            'packages/ai/README.md',
            'packages/bridge-contracts/README.md',
            'packages/bridge-laravel/README.md',
            'packages/bridge-psr/README.md',
            'packages/bridge-remote/README.md',
            'packages/bridge-symfony/README.md',
            'packages/contracts/README.md',
            'packages/core/README.md',
            'packages/database-contracts/README.md',
            'packages/database-pdo/README.md',
            'packages/session-contracts/README.md',
            'packages/lock-contracts/README.md',
            'packages/insight/README.md',
            'packages/job/README.md',
            'packages/scheduler/README.md',
            'packages/mcp/README.md',
            'packages/ai/README.md',
            'packages/migration/README.md',
            'packages/http/README.md',
            'packages/http-client/README.md',
            'packages/i18n/README.md',
            'packages/module/README.md',
            'packages/observe/README.md',
            'packages/plugin/README.md',
            'packages/testing/README.md',
            'packages/view/README.md',
            'packages/view-blade/README.md',
            'packages/view-twig/README.md',
            'packages/dev-tools/README.md',
            'skeleton/README.md',
        ];
    }

    private function roadmapIdentifierPattern()
    {
        return '/\bPhase\s+\d+(?:\.\d+[A-Z0-9]*)*\b/';
    }

    private function anchoredRoadmapIdentifierPattern()
    {
        return '/^\bPhase\s+\d+(?:\.\d+[A-Z0-9]*)*\b$/';
    }

    private function trackedReadmes()
    {
        $readmes = [];

        foreach ($this->trackedFiles() as $file) {
            if ($file === 'DEVELOPMENT.md' || preg_match('/(?:^|\/)readme(?:\.[^\/]+)?$/i', $file)) {
                $readmes[] = $file;
            }
        }

        sort($readmes);

        return $readmes;
    }

    private function trackedFiles()
    {
        $output = [];
        $exitCode = 0;

        exec('git ls-files --cached --others --exclude-standard', $output, $exitCode);

        $this->assertSame(0, $exitCode, 'git ls-files should succeed.');

        $files = array_map(function ($file) {
            return str_replace('\\', '/', $file);
        }, $output);

        return array_values(array_filter($files, function ($file) {
            return ! str_contains($file, '/vendor/') && ! str_starts_with($file, 'vendor/');
        }));
    }

    private function markdownHeadings($content)
    {
        preg_match_all('/^(#{1,6})\s+(.+?)\s*$/m', $content, $matches);

        return array_map(function ($heading) {
            return strtolower(trim($heading));
        }, $matches[2]);
    }

    private function markdownSection($content, $heading)
    {
        $pattern = '/^##\s+' . preg_quote($heading, '/') . '\s*$(.*?)(?=^##\s+|\z)/ms';

        if (preg_match($pattern, $content, $match) !== 1) {
            return '';
        }

        return $match[1];
    }

    private function normalizeRelativePath($baseDirectory, $target)
    {
        $baseParts = $baseDirectory === '.' ? [] : explode('/', $baseDirectory);
        $targetParts = explode('/', str_replace('\\', '/', $target));
        $resolved = $baseParts;

        foreach ($targetParts as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }

            if ($part === '..') {
                array_pop($resolved);
                continue;
            }

            $resolved[] = $part;
        }

        return implode('/', $resolved);
    }

    private function isExternalLink($target)
    {
        return preg_match('/^(?:https?:|mailto:)/i', $target) === 1;
    }

    private function readProjectFile($path)
    {
        $fullPath = $this->root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $path);
        $this->assertFileExists($fullPath, $path . ' should exist before it is read.');

        return file_get_contents($fullPath);
    }

    private function readJsonFile($path)
    {
        $content = $this->readProjectFile($path);
        $json = json_decode($content, true);

        $this->assertSame(JSON_ERROR_NONE, json_last_error(), $path . ' should contain valid JSON: ' . json_last_error_msg());
        $this->assertIsArray($json, $path . ' should decode to a JSON object.');

        return $json;
    }

    private function assertMatchesPattern($pattern, $content): void
    {
        $this->assertSame(1, preg_match($pattern, $content), 'Failed asserting that content matches ' . $pattern);
    }

    private function assertDoesNotMatchPattern($pattern, $content): void
    {
        $this->assertSame(0, preg_match($pattern, $content), 'Failed asserting that content does not match ' . $pattern);
    }
}
