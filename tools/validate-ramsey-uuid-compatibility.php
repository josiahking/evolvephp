<?php

declare(strict_types=1);

use Composer\InstalledVersions;
use Evolve\Core\Container\ServiceRegistry;
use Ramsey\Uuid\Uuid;

$autoload = getenv('EVOLVE_RAMSEY_UUID_CONSUMER_AUTOLOAD');
if (! is_string($autoload) || ! is_file($autoload) || basename($autoload) !== 'autoload.php'
    || basename(dirname($autoload)) !== 'vendor') {
    fwrite(STDERR, "Set EVOLVE_RAMSEY_UUID_CONSUMER_AUTOLOAD to the isolated consumer vendor/autoload.php.\n");
    exit(2);
}
$resolvedAutoload = realpath($autoload);
$taskRootAutoload = realpath(dirname(__DIR__) . '/vendor/autoload.php');
if (! is_string($resolvedAutoload) || ($taskRootAutoload !== false && $resolvedAutoload === $taskRootAutoload)) {
    fwrite(STDERR, "Development autoloader is not an isolated consumer autoloader.\n");
    exit(2);
}
require $resolvedAutoload;
if (InstalledVersions::getRootPackage()['name'] === 'evolvephp/evolvephp') {
    fwrite(STDERR, "Development project autoloader is not an isolated consumer autoloader.\n");
    exit(2);
}
require __DIR__ . '/fixtures/ramsey-uuid-consumer.php';

function checkUuid(bool $condition, string $message): void
{
    if (! $condition) {
        throw new RuntimeException($message);
    }
}

function uuidOrigin(string $class, string $prefix): void
{
    $file = realpath((string) (new ReflectionClass($class))->getFileName());
    $root = realpath($prefix);
    checkUuid(is_string($file) && is_string($root)
        && str_starts_with(str_replace('\\', '/', $file), str_replace('\\', '/', $root) . '/'), "$class loaded from an unexpected origin.");
}

try {
    checkUuid(InstalledVersions::getPrettyVersion('ramsey/uuid') === '4.10.0', 'Unexpected Ramsey UUID version.');
    foreach (['evolvephp/core', 'evolvephp/contracts'] as $package) {
        checkUuid(InstalledVersions::getPrettyVersion($package) === '2.0.x-dev', "Unexpected $package version.");
    }
    uuidOrigin(ServiceRegistry::class, dirname(__DIR__) . '/packages/core/src');
    uuidOrigin(\Evolve\Contracts\Lifecycle\ApplicationLifecycle::class, dirname(__DIR__) . '/packages/contracts/src');
    uuidOrigin(Uuid::class, dirname($autoload) . '/ramsey/uuid/src');

    $four = Uuid::uuid4();
    $seven = Uuid::uuid7();
    foreach ([4 => $four, 7 => $seven] as $version => $uuid) {
        $text = $uuid->toString();
        checkUuid($uuid->getVersion() === $version, "Wrong UUID version $version.");
        checkUuid((bool) preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $text), 'Noncanonical UUID text.');
        checkUuid(Uuid::isValid($text), 'Generated UUID rejected.');
        checkUuid(Uuid::fromString($text)->toString() === $text, 'Text round trip failed.');
        checkUuid(Uuid::fromBytes($uuid->getBytes())->toString() === $text, 'Binary round trip failed.');
        checkUuid(strlen($uuid->getBytes()) === 16, 'UUID binary length changed.');
    }
    foreach (['invalid', '00000000-0000-0000-0000-00000000000z'] as $bad) {
        checkUuid(! Uuid::isValid($bad), 'Malformed UUID accepted.');
        try {
            Uuid::fromString($bad);
            throw new RuntimeException('Malformed UUID parsed.');
        } catch (RuntimeException $error) {
            if ($error->getMessage() === 'Malformed UUID parsed.') {
                throw $error;
            }
        } catch (Throwable) {
            // Expected upstream parse failure.
        }
    }
    try {
        Uuid::fromBytes('short');
        throw new RuntimeException('Malformed UUID bytes parsed.');
    } catch (RuntimeException $error) {
        if ($error->getMessage() === 'Malformed UUID bytes parsed.') {
            throw $error;
        }
    } catch (Throwable) {
        // Expected upstream parse failure.
    }

    $services = new ServiceRegistry();
    checkUuid(! $services->freeze()->has(ApplicationUuidGenerator::class), 'Generator was automatically registered.');
    $services = new ServiceRegistry();
    registerApplicationUuidGenerator($services);
    $container = $services->freeze();
    $generator = $container->get(ApplicationUuidGenerator::class);
    checkUuid($generator === $container->get(ApplicationUuidGenerator::class), 'Application service lifetime changed.');
    checkUuid($generator->generate()->getVersion() === 7, 'Registered generator failed.');
    echo "PASS isolated Ramsey UUID 4.10.0 consumer\n";
} catch (Throwable $error) {
    fwrite(STDERR, 'FAIL Ramsey UUID consumer: ' . $error::class . ': ' . $error->getMessage() . "\n");
    exit(1);
}
