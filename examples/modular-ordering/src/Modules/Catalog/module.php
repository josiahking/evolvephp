<?php

declare(strict_types=1);

use App\Modules\Catalog\CatalogModule;
use Evolve\Contracts\Component\ComponentIdentifier;
use Evolve\Module\ModuleDefinition;
use Evolve\Module\ModuleDescriptor;

return new ModuleDefinition(
    new ModuleDescriptor(new ComponentIdentifier('app/catalog'), 'Catalog', 2),
    CatalogModule::class,
);
