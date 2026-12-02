---
title: Guzzle compatibility
description: Compose upstream Guzzle as an explicit PSR-18 transport.
---

# Guzzle compatibility

An EvolvePHP 2 application can compose `guzzlehttp/guzzle:8.2.0` directly with `MiddlewareClient`. The application needs PHP 8.4 within EvolvePHP Core's `^8.4` requirement. Guzzle is MIT licensed. It is an optional upstream integration, not a first-party adapter or automatically discovered client.

~~~text
composer require guzzlehttp/guzzle:8.2.0 guzzlehttp/psr7:^3.1 psr/http-client:^1.0 psr/http-message:^2.0 evolvephp/http-client:^2.0
~~~

## Send a PSR-18 request

~~~php
<?php

declare(strict_types=1);

use Evolve\Http\Client\MiddlewareClient;
use GuzzleHttp\Client;
use GuzzleHttp\Psr7\Request;
use Psr\Http\Client\ClientInterface;

$transport = new Client(['timeout' => 5.0, 'verify' => true]);
$client = new MiddlewareClient($transport);
$response = $client->sendRequest(new Request('GET', 'https://example.invalid/item'));
$status = $response->getStatusCode();
$body = (string) $response->getBody();
~~~

`MiddlewareClient` accepts a PSR-18 `ClientInterface` transport and zero or more `ClientMiddleware` instances. Middleware enters in constructor order and processes responses in reverse order. Request and response changes use immutable PSR-7 `withHeader()` methods. Middleware can return a response without invoking the transport.

PSR-18 `sendRequest()` returns normal 4xx and 5xx responses and does not automatically follow 3xx redirects. Guzzle convenience methods such as `request()` have different defaults and may apply HTTP error and redirect handling. Network failures propagate as PSR-18 client exceptions; catch `NetworkExceptionInterface` when a network-specific response is needed.

## Application-owned service

~~~php
<?php

declare(strict_types=1);

use Evolve\Core\Container\ServiceLifetime;
use Evolve\Core\Container\ServiceRegistry;
use Evolve\Http\Client\MiddlewareClient;
use GuzzleHttp\Client;
use Psr\Http\Client\ClientInterface;

$transport = new Client(['timeout' => 5.0, 'verify' => true]);
$services = new ServiceRegistry();
$services->register(ClientInterface::class, ServiceLifetime::Application, static fn(): ClientInterface => new MiddlewareClient($transport));
$client = $services->freeze()->get(ClientInterface::class);
~~~

The application chooses timeouts, TLS verification, authentication, redirect handling, credential storage, retry policy, and SSRF protection. Restrict outbound destinations and validate resolved addresses where requests can contain user input. Do not log credentials or sensitive payloads. A Guzzle client does not automatically satisfy Webhooks' `TrustedTransport` security contract.

The isolated checker is `tools/validate-guzzle-compatibility.php`. Set `EVOLVE_GUZZLE_CONSUMER_AUTOLOAD` to the independent consumer's `vendor/autoload.php` before running it. It uses Guzzle's offline `MockHandler`, requires the installed version, and checks class origins.