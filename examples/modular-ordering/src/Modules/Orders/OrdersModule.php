<?php

declare(strict_types=1);

namespace App\Modules\Orders;

use App\Modules\Catalog\Contracts\ProductCatalog;
use App\Modules\Orders\Application\PlaceOrder;
use Evolve\Contracts\Component\ComponentBootContext;
use Evolve\Contracts\Component\Registration\ServiceDefinitionRegistrar;
use Evolve\Module\Module;
use LogicException;
use Psr\Container\ContainerInterface;

final class OrdersModule implements Module
{
    public function register(ServiceDefinitionRegistrar $registrar): void
    {
        $registrar->registerApplication(
            PlaceOrder::class,
            static function (?ContainerInterface $container = null): PlaceOrder {
                if ($container === null) {
                    throw new LogicException('Orders requires a service container.');
                }

                return new PlaceOrder($container->get(ProductCatalog::class));
            },
        );
    }

    public function boot(ComponentBootContext $context): void {}
    public function ready(): void {}
    public function shutdown(): void {}
}
