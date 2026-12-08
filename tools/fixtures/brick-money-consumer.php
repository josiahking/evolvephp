<?php

declare(strict_types=1);

use Brick\Money\AllocationMode;
use Brick\Money\Money;
use Brick\Money\SplitMode;
use Evolve\Core\Container\ServiceLifetime;
use Evolve\Core\Container\ServiceRegistry;

/** Application-owned example; monetary state belongs to one execution only. */
final class MoneyLedger
{
    private Money $balance;

    public function __construct()
    {
        $this->balance = Money::of('0.00', 'USD');
    }

    public function credit(Money $amount): void
    {
        $this->balance = $this->balance->plus($amount);
    }

    public function balance(): Money
    {
        return $this->balance;
    }
}

function registerMoneyLedger(ServiceRegistry $services): void
{
    $services->register(MoneyLedger::class, ServiceLifetime::Execution, static fn(): MoneyLedger => new MoneyLedger());
}

/** @return array{list<Money>, list<Money>} */
function divideSampleAmount(): array
{
    $amount = Money::of('1.00', 'USD');
    return [
        $amount->allocate([2, 3, 1], AllocationMode::FloorToLargestRemainder),
        $amount->split(3, SplitMode::ToFirst),
    ];
}
function sampleMinorAmount(): Money
{
    return Money::ofMinor('1234', 'USD');
}
