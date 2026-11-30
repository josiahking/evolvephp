<?php

declare(strict_types=1);

use Brick\Math\Exception\DivisionByZeroException;
use Brick\Math\Exception\NumberFormatException;
use Brick\Math\Exception\RoundingNecessaryException;
use Brick\Math\RoundingMode;
use Brick\Money\Context\CustomContext;
use Brick\Money\CurrencyConverter;
use Brick\Money\Exception\ContextMismatchException;
use Brick\Money\Exception\CurrencyMismatchException;
use Brick\Money\Exception\ExchangeRateNotFoundException;
use Brick\Money\ExchangeRateProvider\ConfigurableProvider;
use Brick\Money\Money;
use Composer\InstalledVersions;
use Evolve\Core\Container\ServiceRegistry;
use Evolve\Core\Exception\ExecutionScopeClosed;
use Evolve\Core\Exception\ExecutionScopeUnavailable;

$autoload = getenv('EVOLVE_BRICK_MONEY_CONSUMER_AUTOLOAD');
if (! is_string($autoload) || ! is_file($autoload) || basename($autoload) !== 'autoload.php'
    || basename(dirname($autoload)) !== 'vendor') {
    fwrite(STDERR, "Set EVOLVE_BRICK_MONEY_CONSUMER_AUTOLOAD to the isolated consumer vendor/autoload.php.\n");
    exit(2);
}
require $autoload;
require __DIR__ . '/fixtures/brick-money-consumer.php';

function checkMoney(bool $condition, string $message): void
{
    if (! $condition) {
        throw new RuntimeException($message);
    }
}

/** @param class-string<Throwable> $expected */
function expectMoneyFailure(callable $operation, string $expected): void
{
    try {
        $operation();
    } catch (Throwable $error) {
        checkMoney($error instanceof $expected, "Expected $expected, got " . $error::class);
        return;
    }
    throw new RuntimeException("Expected $expected, but operation succeeded.");
}

/** @param list<Money> $parts */
function sumMoney(array $parts): Money
{
    $total = Money::of('0.00', 'USD');
    foreach ($parts as $part) {
        $total = $total->plus($part);
    }
    return $total;
}

function supportsLocaleFormatting(?string $icuVersion): bool
{
    return $icuVersion !== null && version_compare($icuVersion, '62.1', '>=');
}

try {
    checkMoney(class_exists(InstalledVersions::class), 'Composer metadata unavailable.');
    checkMoney(InstalledVersions::getPrettyVersion('brick/money') === '0.15.2', 'Unexpected Brick/Money version.');
    checkMoney(InstalledVersions::getPrettyVersion('evolvephp/core') === '2.0.x-dev', 'Unexpected Core version.');
    checkMoney(InstalledVersions::getPrettyVersion('evolvephp/contracts') === '2.0.x-dev', 'Unexpected Contracts version.');
    $worktree = realpath(dirname(__DIR__));
    $vendor = realpath(dirname($autoload));
    $coreFile = realpath((string) (new ReflectionClass(ServiceRegistry::class))->getFileName());
    $moneyFile = realpath((string) (new ReflectionClass(Money::class))->getFileName());
    checkMoney(
        is_string($worktree) && is_string($coreFile)
        && str_starts_with(str_replace('\\', '/', $coreFile), str_replace('\\', '/', $worktree) . '/packages/core/'),
        'Core did not load from the task worktree.',
    );
    checkMoney(
        is_string($vendor) && is_string($moneyFile)
        && str_starts_with(str_replace('\\', '/', $moneyFile), str_replace('\\', '/', $vendor) . '/brick/money/'),
        'Brick/Money did not load from the isolated consumer.',
    );

    $usd = Money::of('12.34', 'USD');
    $ngn = Money::of('12.34', 'NGN');
    checkMoney((string) $usd->getAmount() === '12.34' && (string) $ngn->getAmount() === '12.34', 'Decimal strings changed.');
    checkMoney((string) sampleMinorAmount()->getAmount() === '12.34', 'USD minor units changed.');
    checkMoney((string) Money::ofMinor('123', 'JPY')->getAmount() === '123', 'JPY minor units changed.');
    expectMoneyFailure(static fn() => Money::of('123.4', 'JPY'), RoundingNecessaryException::class);

    $added = $usd->plus(Money::of('0.66', 'USD'));
    checkMoney((string) $usd->getAmount() === '12.34' && (string) $added->getAmount() === '13.00', 'Addition or immutability failed.');
    checkMoney((string) $added->minus('0.66')->getAmount() === '12.34', 'Subtraction failed.');
    checkMoney((string) $usd->multipliedBy('2')->getAmount() === '24.68', 'Multiplication failed.');
    checkMoney((string) $usd->dividedBy('2')->getAmount() === '6.17', 'Division failed.');
    expectMoneyFailure(static fn() => Money::of('1.005', 'USD'), RoundingNecessaryException::class);
    checkMoney((string) Money::of('1.005', 'USD', roundingMode: RoundingMode::HalfUp)->getAmount() === '1.01', 'Explicit rounding failed.');
    expectMoneyFailure(static fn() => Money::of('1.00', 'USD')->dividedBy('3'), RoundingNecessaryException::class);
    checkMoney((string) Money::of('1.00', 'USD')->dividedBy('3', RoundingMode::HalfUp)->getAmount() === '0.33', 'Division rounding failed.');
    expectMoneyFailure(static fn() => $usd->plus($ngn), CurrencyMismatchException::class);
    expectMoneyFailure(static fn() => $usd->plus(Money::of('1.000', 'USD', new CustomContext(3))), ContextMismatchException::class);
    expectMoneyFailure(static fn() => Money::of('invalid', 'USD'), NumberFormatException::class);
    expectMoneyFailure(static fn() => $usd->dividedBy('0'), DivisionByZeroException::class);

    [$allocated, $split] = divideSampleAmount();
    checkMoney(array_map(static fn(Money $m): string => (string) $m->getAmount(), $allocated) === ['0.33', '0.50', '0.17'], 'Allocation changed.');
    checkMoney(array_map(static fn(Money $m): string => (string) $m->getAmount(), $split) === ['0.34', '0.33', '0.33'], 'Split changed.');
    checkMoney((string) sumMoney($allocated)->getMinorAmount() === '100'
        && (string) sumMoney($split)->getMinorAmount() === '100', 'Minor-unit totals were not preserved.');

    $rates = ConfigurableProvider::builder()->addExchangeRate('USD', 'NGN', '1500')->build();
    $converter = new CurrencyConverter($rates);
    checkMoney((string) $converter->convert(Money::of('1.25', 'USD'), 'NGN')->getAmount() === '1875.00', 'Offline conversion failed.');
    expectMoneyFailure(static fn() => $converter->convert(Money::of('1.25', 'NGN'), 'USD'), ExchangeRateNotFoundException::class);

    $services = new ServiceRegistry();
    registerMoneyLedger($services);
    $root = $services->freeze();
    expectMoneyFailure(static fn() => $root->get(MoneyLedger::class), ExecutionScopeUnavailable::class);
    $first = $services->createExecutionScope();
    try {
        $ledger = $first->get(MoneyLedger::class);
        checkMoney($ledger === $first->get(MoneyLedger::class), 'Execution service was not reused.');
        $ledger->credit(Money::of('5.00', 'USD'));
        checkMoney((string) $ledger->balance()->getAmount() === '5.00', 'First scope ledger failed.');
    } finally {
        $first->close();
    }
    expectMoneyFailure(static fn() => $first->get(MoneyLedger::class), ExecutionScopeClosed::class);
    $second = $services->createExecutionScope();
    try {
        $other = $second->get(MoneyLedger::class);
        checkMoney($other !== $ledger && (string) $other->balance()->getAmount() === '0.00', 'State leaked into second scope.');
    } finally {
        $second->close();
    }
    expectMoneyFailure(static fn() => $second->get(MoneyLedger::class), ExecutionScopeClosed::class);

    $icuVersion = extension_loaded('intl') ? INTL_ICU_VERSION : null;
    if (supportsLocaleFormatting($icuVersion)) {
        checkMoney(Money::of('12.34', 'USD')->formatToLocale('en_US') === '$12.34', 'Locale formatting failed.');
        echo 'PASS locale formatting (ICU ' . $icuVersion . ")\n";
    } else {
        echo "SKIP locale formatting: intl with ICU 62.1+ unavailable\n";
    }
    echo "PASS isolated Brick/Money 0.15.2 consumer: arithmetic, allocation, conversion and sequential scopes\n";
} catch (Throwable $error) {
    fwrite(STDERR, 'FAIL Brick/Money consumer: ' . $error::class . ': ' . $error->getMessage() . "\n");
    exit(1);
}
