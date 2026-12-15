<?php

declare(strict_types=1);

namespace Tests;

use App\Modules\Orders\Application\PlaceOrder;
use Evolve\Contracts\Component\ComponentDependency;
use Evolve\Contracts\Component\ComponentDependencyKind;
use Evolve\Contracts\Component\ComponentGraphDeclaration;
use Evolve\Contracts\Component\ComponentGraphRelations;
use Evolve\Contracts\Component\ComponentIdentifier;
use Evolve\Core\Component\ComponentGraphResolver;
use Evolve\Core\Exception\ComponentDependencyCycle;
use Evolve\Core\Exception\MissingComponentDependency;
use PHPUnit\Framework\TestCase;

final class ModularApplicationTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        spl_autoload_register(static function (string $class): void {
            if (! str_starts_with($class, 'App\\')) {
                return;
            }

            $file = dirname(__DIR__) . '/src/' . str_replace('\\', '/', substr($class, 4)) . '.php';
            if (is_file($file)) {
                require $file;
            }
        });
    }

    public function testExplicitCompositionPlacesAnOrderThroughCatalogContract(): void
    {
        $start = require dirname(__DIR__) . '/bootstrap/application.php';
        [$kernel, $registry] = $start(['app/catalog', 'app/orders']);

        try {
            $place = $registry->freeze()->get(PlaceOrder::class);
            self::assertInstanceOf(PlaceOrder::class, $place);
            $order = $place->place('book', 2);
            self::assertSame('book', $order->sku());
            self::assertSame(2, $order->quantity());
            self::assertSame(5000, $order->totalCents());
        } finally {
            $kernel->shutdown();
        }
    }

    public function testInvalidQuantityAndUnknownSkuAreRejected(): void
    {
        $start = require dirname(__DIR__) . '/bootstrap/application.php';
        [$kernel, $registry] = $start(['app/catalog', 'app/orders']);

        try {
            $place = $registry->freeze()->get(PlaceOrder::class);
            try {
                $place->place('book', 0);
                self::fail('Zero quantity must be rejected.');
            } catch (\InvalidArgumentException $exception) {
                self::assertSame('Quantity must be positive.', $exception->getMessage());
            }
            try {
                $place->place('missing', 1);
                self::fail('Unknown SKU must be rejected.');
            } catch (\InvalidArgumentException $exception) {
                self::assertSame('Unknown SKU.', $exception->getMessage());
            }
        } finally {
            $kernel->shutdown();
        }
    }

    public function testOrdersCannotBeEnabledWithoutCatalog(): void
    {
        $start = require dirname(__DIR__) . '/bootstrap/application.php';
        $this->expectException(MissingComponentDependency::class);
        $start(['app/orders']);
    }

    public function testCoreRejectsCircularDeclaredDependencies(): void
    {
        $catalog = new ComponentIdentifier('app/catalog');
        $orders = new ComponentIdentifier('app/orders');
        $this->expectException(ComponentDependencyCycle::class);
        (new ComponentGraphResolver())->resolve([
            new ComponentGraphDeclaration($catalog, new ComponentGraphRelations([
                new ComponentDependency($orders, ComponentDependencyKind::Required),
            ])),
            new ComponentGraphDeclaration($orders, new ComponentGraphRelations([
                new ComponentDependency($catalog, ComponentDependencyKind::Required),
            ])),
        ]);
    }
}
