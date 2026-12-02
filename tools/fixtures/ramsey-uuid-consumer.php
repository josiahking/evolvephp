<?php

declare(strict_types=1);

use Evolve\Core\Container\ServiceLifetime;
use Evolve\Core\Container\ServiceRegistry;
use Ramsey\Uuid\Uuid;
use Ramsey\Uuid\UuidInterface;

/** Application-owned identifier generator; callers retain persistence responsibility. */
final class ApplicationUuidGenerator
{
    public function generate(): UuidInterface
    {
        return Uuid::uuid7();
    }
}

function registerApplicationUuidGenerator(ServiceRegistry $services): void
{
    $services->register(ApplicationUuidGenerator::class, ServiceLifetime::Application, static fn(): ApplicationUuidGenerator => new ApplicationUuidGenerator());
}
