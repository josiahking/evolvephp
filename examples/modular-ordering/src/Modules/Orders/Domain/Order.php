<?php

declare(strict_types=1);

namespace App\Modules\Orders\Domain;

final readonly class Order
{
    public function __construct(private string $sku, private int $quantity, private int $totalCents) {}

    public function sku(): string
    {
        return $this->sku;
    }
    public function quantity(): int
    {
        return $this->quantity;
    }
    public function totalCents(): int
    {
        return $this->totalCents;
    }
}
