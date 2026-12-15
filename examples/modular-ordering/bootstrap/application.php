<?php

declare(strict_types=1);

use Evolve\Core\ApplicationKernel;
use Evolve\Core\Component\ComponentBootstrapper;
use Evolve\Core\Configuration\ArrayConfiguration;
use Evolve\Core\Container\ServiceRegistry;

return static function (?array $enabled = null): array {
    $modules = require dirname(__DIR__) . '/config/modules.php';
    $registry = new ServiceRegistry();
    $kernel = new ApplicationKernel(
        new ArrayConfiguration(['evolve' => ['components' => ['enabled' => $enabled ?? $modules['enabled']]]]),
        services: $registry,
        components: new ComponentBootstrapper($modules['definitions']),
    );
    $kernel->boot();

    return [$kernel, $registry];
};
