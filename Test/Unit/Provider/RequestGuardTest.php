<?php
declare(strict_types=1);

namespace KramKit\AiAssistant\Test\Unit\Provider;

use KramKit\AiAssistant\Model\Provider\ProviderException;
use KramKit\AiAssistant\Model\Provider\RequestGuard;
use Magento\Framework\App\CacheInterface;
use Magento\Framework\Lock\LockManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RequestGuardTest extends TestCase
{
    public function testRateLimitUsesAControlStatePerRoute(): void
    {
        $state = [];
        $guard = $this->guard($state);
        for ($index = 0; $index < 10; $index++) {
            self::assertSame('success', $guard->run('personal', static fn(): string => 'success'));
        }
        $this->assertBlocked($guard, ProviderException::REQUEST_LIMIT);
        self::assertSame('success', $guard->run('shared', static fn(): string => 'success'));
    }

    public function testCircuitOpensAfterThreeTransientFailuresAndRecoversAfterCooldown(): void
    {
        $state = [];
        $guard = $this->guard($state);
        for ($index = 0; $index < 3; $index++) {
            try {
                $guard->run('personal', static fn() => throw new ProviderException(ProviderException::UNAVAILABLE));
                self::fail('Expected provider outage.');
            } catch (ProviderException $error) {
                self::assertSame(ProviderException::UNAVAILABLE, $error->reason);
            }
        }
        $this->assertBlocked($guard, ProviderException::COOLDOWN);

        $key = 'kramkit_assistant_ai_personal';
        $state[$key]['until'] = time() - 1;
        self::assertSame('recovered', $guard->run('personal', static fn(): string => 'recovered'));
        self::assertSame(0, $state[$key]['failures']);
    }

    public function testQuotaHonorsServerCooldownWithoutRetry(): void
    {
        $state = [];
        $guard = $this->guard($state);
        $started = time();
        $attempts = 0;

        try {
            $guard->run('personal', static function () use (&$attempts): string {
                $attempts++;
                throw new ProviderException(ProviderException::QUOTA, false, 300);
            });
            self::fail('Expected provider quota failure.');
        } catch (ProviderException $error) {
            self::assertSame(ProviderException::QUOTA, $error->reason);
        }
        self::assertSame(1, $attempts);
        self::assertGreaterThanOrEqual($started + 300, $state['kramkit_assistant_ai_personal']['until']);
        $this->assertBlocked($guard, ProviderException::COOLDOWN);
    }

    public function testRetriesOneKnownPreSubmissionFailureAndCountsBothAttempts(): void
    {
        $state = [];
        $guard = $this->guard($state);
        $attempts = 0;
        self::assertSame('success', $guard->run('personal', static function () use (&$attempts): string {
            if (++$attempts === 1) {
                throw new ProviderException(ProviderException::UNAVAILABLE, true);
            }
            return 'success';
        }));
        self::assertSame(2, $attempts);
        self::assertCount(2, $state['kramkit_assistant_ai_personal']['attempts']);
    }

    public function testCannotSendWithoutPersistentControls(): void
    {
        $cache = $this->createStub(CacheInterface::class);
        $cache->method('load')->willReturn(false);
        $cache->method('save')->willReturn(false);
        $locks = $this->createMock(LockManagerInterface::class);
        $locks->expects($this->once())->method('lock')->willReturn(true);
        $locks->expects($this->once())->method('unlock')->willReturn(true);
        $this->assertBlocked(new RequestGuard($cache, $locks), ProviderException::GUARD);
    }

    public function testSharedGatewayNeverRetriesTheChatOperation(): void
    {
        $state = [];
        $guard = $this->guard($state);
        try {
            $guard->run('shared', static fn() => throw new ProviderException(ProviderException::UNAVAILABLE, true));
            self::fail('Expected the shared gateway failure to propagate.');
        } catch (ProviderException $error) {
            self::assertSame(ProviderException::UNAVAILABLE, $error->reason);
        }
        self::assertCount(1, $state['kramkit_assistant_ai_shared']['attempts']);
    }

    #[DataProvider('sharedFailures')]
    public function testSharedErrorsApplyTheAppropriateCooldown(string $reason, int $failures, int $cooldown): void
    {
        $state = [];
        $guard = $this->guard($state);
        $started = time();
        for ($attempt = 0; $attempt < $failures; $attempt++) {
            try {
                $guard->run('shared', static fn() => throw new ProviderException($reason));
                self::fail('Expected shared gateway failure.');
            } catch (ProviderException $error) {
                self::assertSame($reason, $error->reason);
            }
            if ($attempt + 1 < $failures) {
                self::assertSame(0, $state['kramkit_assistant_ai_shared']['until']);
            }
        }

        $until = $state['kramkit_assistant_ai_shared']['until'];
        if ($cooldown === 0) {
            self::assertSame(0, $until);
        } else {
            self::assertGreaterThanOrEqual($started + $cooldown, $until);
            self::assertLessThanOrEqual(time() + $cooldown, $until);
            $this->assertBlocked($guard, ProviderException::COOLDOWN, 'shared');
        }
    }

    public static function sharedFailures(): array
    {
        return [
            'denied' => [ProviderException::SHARED_DENIED, 1, 0],
            'throttled' => [ProviderException::SHARED_RATE_LIMIT, 1, 60],
            'quota reached' => [ProviderException::SHARED_QUOTA, 1, 120],
            'output limit' => [ProviderException::SHARED_INCOMPLETE, 3, 60],
            'timeout' => [ProviderException::SHARED_TIMEOUT, 3, 60],
            'transient gateway failures' => [ProviderException::SHARED_UNAVAILABLE, 3, 60],
        ];
    }

    public function testCannotSendWhileAnotherRequestHoldsTheRouteLock(): void
    {
        $cache = $this->createMock(CacheInterface::class);
        $cache->expects($this->never())->method('load');
        $locks = $this->createMock(LockManagerInterface::class);
        $locks->expects($this->once())->method('lock')->with('kramkit_assistant_ai_personal', 0)->willReturn(false);
        $locks->expects($this->never())->method('unlock');
        $this->assertBlocked(new RequestGuard($cache, $locks), ProviderException::BUSY);
    }

    private function assertBlocked(RequestGuard $guard, string $reason, string $mode = 'personal'): void
    {
        try {
            $guard->run($mode, static fn() => self::fail('Unexpected outbound request.'));
            self::fail('Expected request to be blocked.');
        } catch (ProviderException $error) {
            self::assertSame($reason, $error->reason);
        }
    }

    private function guard(array &$state): RequestGuard
    {
        $cache = $this->createStub(CacheInterface::class);
        $cache->method('load')->willReturnCallback(static function (string $key) use (&$state): string|false {
            return isset($state[$key]) ? json_encode($state[$key], JSON_THROW_ON_ERROR) : false;
        });
        $cache->method('save')->willReturnCallback(static function (string $data, string $key) use (&$state): bool {
            $state[$key] = json_decode($data, true, 4, JSON_THROW_ON_ERROR);
            return true;
        });
        $locks = $this->createStub(LockManagerInterface::class);
        $locks->method('lock')->willReturn(true);
        $locks->method('unlock')->willReturn(true);
        return new RequestGuard($cache, $locks);
    }
}
