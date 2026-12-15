<?php

declare(strict_types=1);

return [
    'modules' => [
        'app/catalog' => [
            'namespace' => 'App\\Modules\\Catalog\\',
            'directory' => 'src/Modules/Catalog',
            'descriptor' => 'src/Modules/Catalog/module.php',
            'entrypoint' => 'App\\Modules\\Catalog\\CatalogModule',
        ],
        'app/orders' => [
            'namespace' => 'App\\Modules\\Orders\\',
            'directory' => 'src/Modules/Orders',
            'descriptor' => 'src/Modules/Orders/module.php',
            'entrypoint' => 'App\\Modules\\Orders\\OrdersModule',
        ],
    ],
    'sources' => [
        'src/Modules/Catalog/CatalogModule.php' => 'App\\Modules\\Catalog\\CatalogModule',
        'src/Modules/Catalog/Contracts/ProductCatalog.php' => 'App\\Modules\\Catalog\\Contracts\\ProductCatalog',
        'src/Modules/Catalog/Infrastructure/InMemoryProductCatalog.php' => 'App\\Modules\\Catalog\\Infrastructure\\InMemoryProductCatalog',
        'src/Modules/Orders/OrdersModule.php' => 'App\\Modules\\Orders\\OrdersModule',
        'src/Modules/Orders/Application/PlaceOrder.php' => 'App\\Modules\\Orders\\Application\\PlaceOrder',
        'src/Modules/Orders/Domain/Order.php' => 'App\\Modules\\Orders\\Domain\\Order',
    ],
];
