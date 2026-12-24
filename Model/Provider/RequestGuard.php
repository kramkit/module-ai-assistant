<?php
declare(strict_types=1);

namespace KramKit\AiAssistant\Model\Provider;

use Magento\Framework\App\CacheInterface;
use Magento\Framework\Lock\LockManagerInterface;

class RequestGuard
{
    private const ATTEMPTS_PER_MINUTE = 10;
    private const CIRCUIT_FAILURES = 3;
    private const CIRCUIT_SECONDS = 60;
    private const RATE_LIMIT_SECONDS = 60;
    private const QUOTA_SECONDS = 120;

    public function __construct(
        private readonly CacheInterface $cache,
        private readonly LockManagerInterface $locks
    ) {
    }

    /** @param callable(): string $send */
    public function run(string $mode, callable $send): string
    {
        $key = 'kramkit_assistant_ai_' . $mode;
        try {
            $locked = $this->locks->lock($key, 0);
        } catch (\Exception) {
            throw new ProviderException(ProviderException::GUARD);
        }
        if (!$locked) {
            throw new ProviderException(ProviderException::BUSY);
        }

        try {
            $state = $this->load($key);
            for ($attempt = 0; ; $attempt++) {
                $this->reserve($key, $state);
                try {
                    $result = $send();
                } catch (ProviderException $error) {
                    $this->recordFailure($key, $state, $error);
                    // A retry is allowed only when no HTTP request reached a personal provider.
                    if ($mode !== 'personal' || $attempt !== 0 || !$error->retryBeforeSend || $state['until'] > time()) {
                        throw $error;
                    }
                    usleep(150000);
                    continue;
                }

                $state['failures'] = 0;
                $state['until'] = 0;
                $this->save($key, $state);
                return $result;
            }
        } finally {
            try {
                $released = $this->locks->unlock($key);
            } catch (\Exception) {
                throw new ProviderException(ProviderException::GUARD);
            }
            if (!$released) {
                throw new ProviderException(ProviderException::GUARD);
            }
        }
    }

    private function load(string $key): array
    {
        try {
            $cached = $this->cache->load($key);
        } catch (\Exception) {
            throw new ProviderException(ProviderException::GUARD);
        }
        if ($cached === false) {
            return ['attempts' => [], 'failures' => 0, 'until' => 0];
        }

        $state = is_string($cached) ? json_decode($cached, true, 4) : null;
        if (!is_array($state) || !is_array($state['attempts'] ?? null)
            || count($state['attempts']) > self::ATTEMPTS_PER_MINUTE
            || array_filter($state['attempts'], static fn(mixed $value): bool => !is_int($value))
            || !is_int($state['failures'] ?? null) || !is_int($state['until'] ?? null)
        ) {
            throw new ProviderException(ProviderException::GUARD);
        }
        return $state;
    }

    private function reserve(string $key, array &$state): void
    {
        $now = time();
        if ($state['until'] > $now) {
            throw new ProviderException(ProviderException::COOLDOWN);
        }
        $state['attempts'] = array_values(array_filter($state['attempts'], static fn(int $at): bool => $at > $now - 60));
        if (count($state['attempts']) >= self::ATTEMPTS_PER_MINUTE) {
            throw new ProviderException(ProviderException::REQUEST_LIMIT);
        }
        $state['attempts'][] = $now;
        $this->save($key, $state);
    }

    private function recordFailure(string $key, array &$state, ProviderException $error): void
    {
        $cooldown = $error->retryAfter ?? 0;
        if (in_array($error->reason, [ProviderException::QUOTA, ProviderException::SHARED_QUOTA], true)) {
            $cooldown = max($cooldown, self::QUOTA_SECONDS);
        } elseif ($error->reason === ProviderException::SHARED_RATE_LIMIT) {
            $cooldown = max($cooldown, self::RATE_LIMIT_SECONDS);
        } elseif (in_array(
            $error->reason,
            [
                ProviderException::UNAVAILABLE,
                ProviderException::SHARED_UNAVAILABLE,
                ProviderException::SHARED_TIMEOUT,
                ProviderException::SHARED_INCOMPLETE,
                ProviderException::INVALID_RESPONSE,
            ],
            true
        )) {
            $state['failures'] = min(self::CIRCUIT_FAILURES, $state['failures'] + 1);
            if ($state['failures'] >= self::CIRCUIT_FAILURES) {
                $cooldown = max($cooldown, self::CIRCUIT_SECONDS);
            }
        }
        $state['until'] = $cooldown > 0 ? time() + $cooldown : 0;
        $this->save($key, $state);
    }

    private function save(string $key, array $state): void
    {
        $lifetime = max(180, $state['until'] - time() + 60);
        try {
            $saved = $this->cache->save(json_encode($state, JSON_THROW_ON_ERROR), $key, [], $lifetime);
        } catch (\Exception) {
            throw new ProviderException(ProviderException::GUARD);
        }
        if (!$saved) {
            throw new ProviderException(ProviderException::GUARD);
        }
    }
}
