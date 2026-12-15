<?php

declare(strict_types=1);

namespace App\Modules\Orders\Application;

use App\Modules\Catalog\Contracts\ProductCatalog;
use App\Modules\Orders\Domain\Order;
use InvalidArgumentException;

final readonly class PlaceOrder
{
    public function __construct(private ProductCatalog $catalog) {}

    public function place(string $sku, int $quantity): Order
    {
        if ($quantity < 1) {
            throw new InvalidArgumentException('Quantity must be positive.');
        }

        $priceCents = $this->catalog->priceCents($sku);
        if ($priceCents === null) {
            throw new InvalidArgumentException('Unknown SKU.');
        }

        return new Order($sku, $quantity, $priceCents * $quantity);
    }
}
