<?php

declare(strict_types=1);

use Deptrac\Deptrac\Contract\Config\Collector\ClassLikeConfig;
use Deptrac\Deptrac\Contract\Config\DeptracConfig;
use Deptrac\Deptrac\Contract\Config\Layer;
use Deptrac\Deptrac\Contract\Config\Ruleset;
use Evolve\Contracts\Component\ComponentDefinition;
use Evolve\Contracts\Component\ComponentDependencyKind;

return static function (DeptracConfig $config): void {
    $root = __DIR__;
    $policy = require $root . '/tools/architecture-policy.php';
    $modules = require $root . '/config/modules.php';
    $layers = [];
    $rules = [];
    $ids = [];

    foreach ($policy['modules'] as $id => $module) {
        $prefix = $module['namespace'];
        $contracts = Layer::withName($id . ':contracts')->collectors(
            ClassLikeConfig::create('^' . $prefix . 'Contracts\\.*'),
        );
        $internal = Layer::withName($id . ':internal')->collectors(
            ClassLikeConfig::create('^' . $prefix . '(?!Contracts\\).*'),
        );
        $layers[] = $contracts;
        $layers[] = $internal;
        $ids[$id] = ['contracts' => $contracts, 'internal' => $internal];
        $rules[] = Ruleset::forLayer($contracts)->accesses($contracts);
    }

    $framework = Layer::withName('Framework')->collectors(
        ClassLikeConfig::create('^(Evolve|Psr)\\.*'),
    );
    $layers[] = $framework;
    $rules[] = Ruleset::forLayer($framework)->accesses($framework);

    foreach ($modules['definitions'] as $definition) {
        if (! $definition instanceof ComponentDefinition || ! isset($ids[$definition->identifier()->value()])) {
            throw new RuntimeException('Descriptor is outside the architecture inventory.');
        }
        $id = $definition->identifier()->value();
        $allowed = [$ids[$id]['internal'], $ids[$id]['contracts'], $framework];
        foreach ($definition->graphDeclaration()->relations()->dependencies() as $dependency) {
            if ($dependency->kind() !== ComponentDependencyKind::Required || ! isset($ids[$dependency->target()->value()])) {
                throw new RuntimeException('Architecture dependency is not a known required module.');
            }
            $allowed[] = $ids[$dependency->target()->value()]['contracts'];
        }
        $rules[] = Ruleset::forLayer($ids[$id]['internal'])->accesses(...$allowed);
    }

    $config->paths($root . '/src')->layers(...$layers)->rulesets(...$rules);
};
