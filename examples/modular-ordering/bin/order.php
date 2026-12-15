<?php

declare(strict_types=1);

use App\Modules\Orders\Application\PlaceOrder;

require dirname(__DIR__) . '/vendor/autoload.php';
$start = require dirname(__DIR__) . '/bootstrap/application.php';
[$kernel, $registry] = $start();
try {
    $place = $registry->freeze()->get(PlaceOrder::class);
    $order = $place->place('book', 2);
    echo $order->sku() . ' x' . $order->quantity() . ' = ' . $order->totalCents() . ' cents' . PHP_EOL;
} finally {
    $kernel->shutdown();
}
