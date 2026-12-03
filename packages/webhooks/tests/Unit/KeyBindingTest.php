<?php

declare(strict_types=1);

namespace Evolve\Webhooks\Tests\Unit;

require_once __DIR__ . '/../../src/Signature.php';
require_once __DIR__ . '/../../src/ReplayStore.php';
require_once __DIR__ . '/../../src/KeyProvider.php';
require_once __DIR__ . '/../../src/Verifier.php';

use Evolve\Webhooks\KeyProvider;
use Evolve\Webhooks\ReplayStore;
use Evolve\Webhooks\Signature;
use Evolve\Webhooks\Verifier;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class KeyBindingTest extends TestCase
{
    public function testThrowingKeyProviderDoesNotConsumeReplayClaim(): void
    {
        $store = new CountingReplayStore();
        $headers = Signature::sign('{}', 'delivery-1', 'key-1', 'secret', 1000);
        $throwingKeys = new class implements KeyProvider {
            public function resolve(string $keyId, int $at): ?string
            {
                throw new RuntimeException('Synthetic key resolution failure.');
            }
        };
        $validKeys = new class implements KeyProvider {
            public function resolve(string $keyId, int $at): ?string
            {
                return $keyId === 'key-1' ? 'secret' : null;
            }
        };

        self::assertFalse((new Verifier($store, $throwingKeys))->verify('{}', $headers, 1000, 60));
        self::assertSame(0, $store->claimCalls);
        self::assertSame(0, $store->successfulClaims);

        $verifier = new Verifier($store, $validKeys);
        self::assertTrue($verifier->verify('{}', $headers, 1000, 60));
        self::assertSame(1, $store->claimCalls);
        self::assertSame(1, $store->successfulClaims);
        self::assertFalse($verifier->verify('{}', $headers, 1000, 60));
        self::assertSame(2, $store->claimCalls);
        self::assertSame(1, $store->successfulClaims);
    }

    public function testEmptyResolvedSecretDoesNotConsumeReplayClaim(): void
    {
        $store = new CountingReplayStore();
        $headers = Signature::sign('{}', 'delivery-1', 'key-1', 'secret', 1000);
        $emptyKeys = new class implements KeyProvider {
            public function resolve(string $keyId, int $at): string
            {
                return '';
            }
        };
        $validKeys = new class implements KeyProvider {
            public function resolve(string $keyId, int $at): ?string
            {
                return $keyId === 'key-1' ? 'secret' : null;
            }
        };

        self::assertFalse((new Verifier($store, $emptyKeys))->verify('{}', $headers, 1000, 60));
        self::assertSame(0, $store->claimCalls);
        self::assertSame(0, $store->successfulClaims);

        $verifier = new Verifier($store, $validKeys);
        self::assertTrue($verifier->verify('{}', $headers, 1000, 60));
        self::assertSame(1, $store->claimCalls);
        self::assertSame(1, $store->successfulClaims);
        self::assertFalse($verifier->verify('{}', $headers, 1000, 60));
        self::assertSame(2, $store->claimCalls);
        self::assertSame(1, $store->successfulClaims);
    }

    public function testAlteredBodyDoesNotConsumeReplayClaim(): void
    {
        $store = new CountingReplayStore();
        $keys = new class implements KeyProvider {
            public function resolve(string $keyId, int $at): ?string
            {
                return $keyId === 'key-1' ? 'secret' : null;
            }
        };
        $headers = Signature::sign('{}', 'delivery-1', 'key-1', 'secret', 1000);
        $verifier = new Verifier($store, $keys);

        self::assertFalse($verifier->verify('{"altered":true}', $headers, 1000, 60));
        self::assertSame(0, $store->claimCalls);
        self::assertSame(0, $store->successfulClaims);

        self::assertTrue($verifier->verify('{}', $headers, 1000, 60));
        self::assertSame(1, $store->claimCalls);
        self::assertSame(1, $store->successfulClaims);
        self::assertFalse($verifier->verify('{}', $headers, 1000, 60));
        self::assertSame(2, $store->claimCalls);
        self::assertSame(1, $store->successfulClaims);
    }

    public function testExpiredTimestampDoesNotConsumeReplayClaim(): void
    {
        $store = new CountingReplayStore();
        $keys = new class implements KeyProvider {
            public function resolve(string $keyId, int $at): ?string
            {
                return $keyId === 'key-1' ? 'secret' : null;
            }
        };
        $expired = Signature::sign('{}', 'delivery-1', 'key-1', 'secret', 900);
        $fresh = Signature::sign('{}', 'delivery-1', 'key-1', 'secret', 1000);
        $verifier = new Verifier($store, $keys);

        self::assertFalse($verifier->verify('{}', $expired, 1000, 60));
        self::assertSame(0, $store->claimCalls);
        self::assertSame(0, $store->successfulClaims);

        self::assertTrue($verifier->verify('{}', $fresh, 1000, 60));
        self::assertSame(1, $store->claimCalls);
        self::assertSame(1, $store->successfulClaims);
        self::assertFalse($verifier->verify('{}', $fresh, 1000, 60));
        self::assertSame(2, $store->claimCalls);
        self::assertSame(1, $store->successfulClaims);
    }

    public function testUnknownKeyIdentifierFailsBeforeReplayClaim(): void
    {
        $keys = new class implements KeyProvider {
            public function resolve(string $keyId, int $at): ?string
            {
                return $keyId === 'key-2' ? 'secret' : null;
            }
        };
        $store = new class implements ReplayStore {
            public bool $called = false;
            public function claim(string $key, int $expiresAt): bool
            {
                $this->called = true;
                return true;
            }
        };
        $headers = Signature::sign('{}', 'delivery-1', 'key-1', 'secret', 1000);
        self::assertFalse((new Verifier($store, $keys))->verify('{}', $headers, 1000, 60));
        self::assertFalse($store->called);
    }

    public function testTamperedIdentityHeadersFailBeforeReplayClaim(): void
    {
        $keys = new class implements KeyProvider {
            public function resolve(string $keyId, int $at): ?string
            {
                return $keyId === 'key-1' ? 'secret' : null;
            }
        };
        $store = new class implements ReplayStore {
            public int $calls = 0;
            public function claim(string $key, int $expiresAt): bool
            {
                ++$this->calls;
                return true;
            }
        };
        $signed = Signature::sign('{}', 'delivery-1', 'key-1', 'secret', 1000, 'event-1');
        foreach (['Idempotency-Key' => 'delivery-2', 'X-Evolve-Webhook-Event' => 'event-2'] as $name => $value) {
            $changed = $signed;
            $changed[$name] = $value;
            self::assertFalse((new Verifier($store, $keys))->verify('{}', $changed, 1000, 60));
        }
        self::assertSame(0, $store->calls);
        self::assertTrue((new Verifier($store, $keys))->verify('{}', $signed, 1000, 60));
        self::assertSame(1, $store->calls);
    }

    public function testColonBearingKeyAndDeliveryIdentifiersHaveIndependentReplayClaims(): void
    {
        $keys = new class implements KeyProvider {
            public function resolve(string $keyId, int $at): ?string
            {
                return in_array($keyId, ['a:b', 'a'], true) ? 'secret' : null;
            }
        };
        $store = new class implements ReplayStore {
            /** @var array<string, true> */
            public array $seen = [];
            public function claim(string $key, int $expiresAt): bool
            {
                if (isset($this->seen[$key])) {
                    return false;
                }
                $this->seen[$key] = true;
                return true;
            }
        };
        $verifier = new Verifier($store, $keys);
        $first = Signature::sign('{}', 'c', 'a:b', 'secret', 1000);
        $second = Signature::sign('{}', 'b:c', 'a', 'secret', 1000);
        self::assertTrue($verifier->verify('{}', $first, 1000, 60));
        self::assertTrue($verifier->verify('{}', $second, 1000, 60));
        self::assertCount(2, $store->seen);
        self::assertFalse($verifier->verify('{}', $first, 1000, 60));
        self::assertFalse($verifier->verify('{}', $second, 1000, 60));
    }
}

final class CountingReplayStore implements ReplayStore
{
    public int $claimCalls = 0;
    public int $successfulClaims = 0;

    /** @var array<string, true> */
    private array $claimed = [];

    public function claim(string $key, int $expiresAt): bool
    {
        ++$this->claimCalls;
        if (isset($this->claimed[$key])) {
            return false;
        }

        $this->claimed[$key] = true;
        ++$this->successfulClaims;

        return true;
    }
}
