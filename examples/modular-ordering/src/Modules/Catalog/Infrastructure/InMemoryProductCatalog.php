<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Infrastructure;

use App\Modules\Catalog\Contracts\ProductCatalog;

final class InMemoryProductCatalog implements ProductCatalog
{
    public function priceCents(string $sku): ?int
    {
        return ['book' => 2500, 'pen' => 300][$sku] ?? null;
    }
}
