---
title: Brick/Money compatibility
description: Use upstream Brick/Money directly with EvolvePHP 2 public APIs.
---

# Brick/Money compatibility

EvolvePHP 2 applications can use upstream `brick/money:0.15.2` directly. Brick/Money requires PHP `^8.2`; the EvolvePHP 2 Core and Contracts packages in this manual require PHP `^8.4`. Brick/Money is MIT licensed. This guide describes direct compatibility, not a first-party EvolvePHP package, automatic service registration, an exchange-rate provider, or financial-compliance certification.

Install it in the application with Composer:

~~~text
composer require brick/money:0.15.2
~~~

The examples assume the application's Composer autoloader is already loaded. Pass decimal **strings** or integer minor-unit **strings**; never construct money from native PHP floats.

## Amounts, arithmetic and rounding

~~~php
<?php

declare(strict_types=1);

use Brick\Math\RoundingMode;
use Brick\Money\AllocationMode;
use Brick\Money\Money;
use Brick\Money\SplitMode;

$usd = Money::of('12.34', 'USD');
$ngn = Money::of('12.34', 'NGN');
$minor = Money::ofMinor('1234', 'USD'); // USD 12.34
$yen = Money::ofMinor('123', 'JPY'); // JPY 123; zero decimal places

$added = $usd->plus(Money::of('0.66', 'USD'));
$subtracted = $added->minus('0.66');
$doubled = $usd->multipliedBy('2');
$halved = $usd->dividedBy('2');
$rounded = Money::of('1.005', 'USD', roundingMode: RoundingMode::HalfUp); // USD 1.01

$amount = Money::of('1.00', 'USD');
$allocated = $amount->allocate([2, 3, 1], AllocationMode::FloorToLargestRemainder);
// USD 0.33, USD 0.50, USD 0.17
$split = $amount->split(3, SplitMode::ToFirst);
// USD 0.34, USD 0.33, USD 0.33
~~~

Arithmetic returns new values: `$usd` remains USD 12.34 after `plus()`. The allocation and split each preserve all 100 USD minor units. `Money::of('1.005', 'USD')` or dividing USD 1.00 by 3 without a rounding mode throws `RoundingNecessaryException`. An explicit `RoundingMode` makes the result deterministic. Adding USD to NGN throws `CurrencyMismatchException`; adding monies with different contexts throws `ContextMismatchException`. Invalid numeric input and division by zero also throw. Validate external input before constructing money and handle these failures at the application boundary; do not silently coerce values or hide a required rounding decision.

## Application-owned service and execution lifetime

Use EvolvePHP's public `ServiceRegistry` only when a service is useful to your application. The application owns its state and registration. The isolated checker registers a `MoneyLedger` with `ServiceLifetime::Execution`, resolves it in two sequential scopes, closes both, and confirms that a balance in the first scope does not appear in the second. See [the consumer fixture](https://github.com/josiahking/evolvephp/blob/2.x/tools/fixtures/brick-money-consumer.php) and run `tools/validate-brick-money-compatibility.php` with `EVOLVE_BRICK_MONEY_CONSUMER_AUTOLOAD` set to an isolated consumer's `vendor/autoload.php`. There is no automatic money service.

## Optional fixed offline exchange rate

Brick/Money 0.15.2 provides `ConfigurableProvider` and `CurrencyConverter` for a fixed application-supplied rate:

~~~php
<?php

declare(strict_types=1);

use Brick\Money\CurrencyConverter;
use Brick\Money\ExchangeRateProvider\ConfigurableProvider;
use Brick\Money\Money;

$rates = ConfigurableProvider::builder()->addExchangeRate('USD', 'NGN', '1500')->build();
$converter = new CurrencyConverter($rates);
$converted = $converter->convert(Money::of('1.25', 'USD'), 'NGN'); // NGN 1875.00
~~~

The rate `1500` is an offline demonstration value, not a live or market-accurate quote. The application must choose the rate source, effective time, precision, rounding, audit trail, and failure policy. A missing pair raises `ExchangeRateNotFoundException`; no network rate lookup is configured here.

## Formatting, storage and limits

`formatToLocale('en_US')` is optional and requires `ext-intl` linked with ICU **62.1 or later**. The isolated checker runs locale formatting only when that requirement is met. Formatting is for display; Brick/Money may use a float internally for locale formatting and rejects amounts it cannot represent accurately. Keep arithmetic and stored values in exact money types and decimal strings. Persist the currency code and exact decimal amount or minor-unit string together, with an explicit context and rounding policy where applicable. Avoid JSON numeric values, floating-point database columns, and implicit conversion on serialization.

This compatibility check covers the stated upstream version and EvolvePHP public service APIs. It does not choose tax treatment, exchange-rate policy, persistence schema, tenant authorization, or regulatory rules. Review those decisions for each financial domain. The checker uses Composer-installed packages from its own consumer and does not certify other Brick/Money versions.