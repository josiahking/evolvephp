<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Contracts;

interface ProductCatalog
{
    public function priceCents(string $sku): ?int;
}
