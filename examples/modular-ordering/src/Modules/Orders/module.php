<?php

declare(strict_types=1);

use App\Modules\Orders\OrdersModule;
use Evolve\Contracts\Component\ComponentDependency;
use Evolve\Contracts\Component\ComponentDependencyKind;
use Evolve\Contracts\Component\ComponentGraphRelations;
use Evolve\Contracts\Component\ComponentIdentifier;
use Evolve\Module\ModuleDefinition;
use Evolve\Module\ModuleDescriptor;

return new ModuleDefinition(
    new ModuleDescriptor(
        new ComponentIdentifier('app/orders'),
        'Orders',
        2,
        new ComponentGraphRelations([
            new ComponentDependency(new ComponentIdentifier('app/catalog'), ComponentDependencyKind::Required),
        ]),
    ),
    OrdersModule::class,
);
