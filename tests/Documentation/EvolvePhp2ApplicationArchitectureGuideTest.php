<?php

use PHPUnit\Framework\TestCase;

final class EvolvePhp2ApplicationArchitectureGuideTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = dirname(__DIR__, 2);
    }

    public function testPublicGuidanceShowsOptionalModularCompositionAndBoundaries(): void
    {
        $manual = file_get_contents($this->root . '/website/docs/next/concepts/architecture.md');
        $skeleton = file_get_contents($this->root . '/skeleton/README.md');
        $agents = file_get_contents($this->root . '/skeleton/AGENTS.md');
        $devTools = file_get_contents($this->root . '/packages/dev-tools/README.md');

        foreach ([$manual, $skeleton, $agents, $devTools] as $content) {
            self::assertIsString($content);
            self::assertStringContainsString('module:new Billing --profile=modular', $content);
            self::assertStringContainsString('public contracts', $content);
            self::assertStringContainsString('explicit', $content);
        }
        self::assertStringContainsString('negative tests', $agents);
        self::assertStringContainsString('tenant', $agents);
        self::assertStringContainsString('architecture:check', $manual);
        self::assertStringContainsString('dynamic', $manual);
        self::assertStringContainsString('examples/modular-ordering', $manual);
    }

    public function testReferenceCheckerIsOptionalAndSkeletonDependencyClosureIsUnchanged(): void
    {
        $skeleton = json_decode((string) file_get_contents($this->root . '/skeleton/composer.json'), true, 512, JSON_THROW_ON_ERROR);
        $example = json_decode((string) file_get_contents($this->root . '/examples/modular-ordering/composer.json'), true, 512, JSON_THROW_ON_ERROR);

        self::assertArrayNotHasKey('deptrac/deptrac', $skeleton['require']);
        self::assertArrayNotHasKey('deptrac/deptrac', $skeleton['require-dev']);
        self::assertArrayNotHasKey('deptrac/deptrac', $example['require']);
        self::assertSame('4.7.3', $example['require-dev']['deptrac/deptrac']);
        self::assertSame('@php tools/check-architecture.php', $example['scripts']['architecture:check']);
    }
}
