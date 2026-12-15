# Modular ordering source preview

This independently installable sample application uses synthetic Catalog and Orders modules. It is not a published framework package or a production ordering system. Catalog owns an in-memory price list and exposes the `ProductCatalog` public contracts interface. Orders declares `app/catalog` as required and injects that contract into `PlaceOrder`. The application explicitly loads both descriptors and enables both IDs before booting `ApplicationKernel`.

After supplying Composer repositories for the current source packages, run:

```text
composer install
php bin/order.php
composer test
composer architecture:check
```

The CLI prints `book x2 = 5000 cents` with the fixture prices. `composer install --no-dev` retains the runtime demo but omits PHPUnit and Deptrac. This directory intentionally has no committed lockfile; an offline source validation uses copied package repositories and root-locked external dependency metadata. The source preview does not claim current source publication.

`architecture:check` uses the application-owned `tools/architecture-policy.php`, `deptrac.php` and trusted descriptors. It lints project-owned PHP first, checks every declared PSR-4 source file against an exact class/namespace inventory, validates the component graph with Core, checks Deptrac layer coverage, then classifies the analyzer's JSON and native exit. Exit 0 means bounded checks passed; 1 is a confirmed boundary or graph violation; 2 is incomplete/unsupported coverage; 3 is an operational failure. All nonzero results fail CI. It does not execute the application bootstrap during Deptrac analysis. Dynamic class names and reflection require separate review. Structural success does not establish tenant authorization, security clearance or deployment readiness.
