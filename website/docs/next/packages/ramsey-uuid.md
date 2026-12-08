---
title: Ramsey UUID compatibility
description: Use upstream Ramsey UUID directly with EvolvePHP 2 public service registration.
---

# Ramsey UUID compatibility

An EvolvePHP 2 application can use upstream `ramsey/uuid:4.10.0` directly. The application needs PHP 8.4 within EvolvePHP Core's `^8.4` requirement. Ramsey UUID is MIT licensed. It is optional: EvolvePHP does not install, register, or substitute an identifier generator.

~~~text
composer require ramsey/uuid:4.10.0
~~~

## Generate and parse

~~~php
<?php

declare(strict_types=1);

use Ramsey\Uuid\Uuid;

$random = Uuid::uuid4();
$orderedByTime = Uuid::uuid7();
$text = $orderedByTime->toString();
$version = $orderedByTime->getVersion(); // 7
$valid = Uuid::isValid($text);
$parsed = Uuid::fromString($text);
$binary = $parsed->getBytes();
$restored = Uuid::fromBytes($binary);
~~~

`toString()` gives canonical lowercase hyphenated text. `getBytes()` gives 16 binary bytes; `fromBytes()` and `fromString()` reconstruct a UUID. Validate untrusted text with `Uuid::isValid()` and handle parse failures. Malformed text or binary input fails instead of yielding an identifier.

UUID v7 embeds a timestamp and generally sorts by creation time. Do not assume strict monotonic order across workers, processes, or hosts. UUID generation is not a database uniqueness guarantee. The application owns identifier persistence, database uniqueness constraints, collision handling, and authorization checks for any resource identified by a UUID.

## Application-owned registration

~~~php
<?php

declare(strict_types=1);

use Evolve\Core\Container\ServiceLifetime;
use Evolve\Core\Container\ServiceRegistry;
use Ramsey\Uuid\Uuid;
use Ramsey\Uuid\UuidInterface;

final class ApplicationUuidGenerator
{
    public function generate(): UuidInterface
    {
        return Uuid::uuid7();
    }
}

$services = new ServiceRegistry();
$services->register(ApplicationUuidGenerator::class, ServiceLifetime::Application, static fn(): ApplicationUuidGenerator => new ApplicationUuidGenerator());
$generator = $services->freeze()->get(ApplicationUuidGenerator::class);
$id = $generator->generate();
~~~

This stateless generator uses application lifetime; callers choose when and where to generate IDs. There is no framework registration or replacement of existing identifiers.

The isolated checker is `tools/validate-ramsey-uuid-compatibility.php`. Set `EVOLVE_RAMSEY_UUID_CONSUMER_AUTOLOAD` to the independent consumer's `vendor/autoload.php` before running it. The checker rejects missing or incorrect autoload paths and unexpected versions.