<?php

declare(strict_types=1);

namespace App\Modules\Catalog;

use App\Modules\Catalog\Contracts\ProductCatalog;
use App\Modules\Catalog\Infrastructure\InMemoryProductCatalog;
use Evolve\Contracts\Component\ComponentBootContext;
use Evolve\Contracts\Component\Registration\ServiceDefinitionRegistrar;
use Evolve\Module\Module;

final class CatalogModule implements Module
{
    public function register(ServiceDefinitionRegistrar $registrar): void
    {
        $registrar->registerApplication(ProductCatalog::class, static fn(): ProductCatalog => new InMemoryProductCatalog());
    }

    public function boot(ComponentBootContext $context): void {}
    public function ready(): void {}
    public function shutdown(): void {}
}
