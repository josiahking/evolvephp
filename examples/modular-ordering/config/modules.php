<?php

declare(strict_types=1);

return [
    'definitions' => [
        require dirname(__DIR__) . '/src/Modules/Catalog/module.php',
        require dirname(__DIR__) . '/src/Modules/Orders/module.php',
    ],
    'enabled' => ['app/catalog', 'app/orders'],
];
