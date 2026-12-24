<?php
declare(strict_types=1);

namespace KramKit\AiAssistant\Model\Provider;

use KramKit\AiAssistant\Api\CentralInterface;
use KramKit\AiAssistant\Api\ChatConnectionInterface;
use KramKit\AiAssistant\Api\Provider\AdapterInterface;

class Router
{
    /** @param array<string, AdapterInterface> $adapters */
    public function __construct(
        private readonly Settings $settings,
        private readonly CentralInterface $central,
        private readonly RequestGuard $guard,
        private readonly array $adapters = []
    ) {
    }

    public function conversationScope(): ?string
    {
        if ($this->settings->mode() === 'personal') {
            return $this->settings->conversationScope();
        }
        return $this->central instanceof ChatConnectionInterface ? $this->central->chatScope() : null;
    }

    /** @param list<array{role: string, content: string}> $messages */
    public function complete(
        array $messages,
        array $schema,
        ?string $conversationScope = null,
        ?string $adminLocale = null
    ): string {
        if (!$this->settings->enabled()) {
            throw new ProviderException(ProviderException::DISABLED);
        }
        $mode = $this->settings->mode();
        if ($mode === 'personal') {
            if ($conversationScope !== null && !hash_equals($this->settings->conversationScope(), $conversationScope)) {
                throw new ProviderException(ProviderException::STALE_CONVERSATION);
            }
            $config = $this->settings->personal();
            $adapter = $this->adapters[$config->adapter] ?? null;
            if (!$adapter instanceof AdapterInterface) {
                throw new ProviderException(ProviderException::SETTINGS);
            }
            return $this->guard->run($mode, fn(): string => $this->response($adapter->complete($config, $messages, $schema)));
        }

        if ($this->central instanceof ChatConnectionInterface) {
            $conversationScope ??= $this->central->chatScope();
            $connected = $conversationScope !== null;
        } else {
            if ($conversationScope !== null) {
                throw new ProviderException(ProviderException::STALE_CONVERSATION);
            }
            $connected = $this->central->connected();
        }
        if (!$connected) {
            throw new ProviderException(ProviderException::SHARED_ACCESS);
        }
        return $this->guard->run(
            $mode,
            fn(): string => $this->shared($messages, $schema, $conversationScope, $adminLocale)
        );
    }

    private function shared(
        array $messages,
        array $schema,
        ?string $conversationScope,
        ?string $adminLocale
    ): string {
        $payload = ['messages' => $messages, 'schema' => $schema];
        if ($adminLocale !== null) {
            $payload['locale'] = $adminLocale;
        }
        $result = $this->central instanceof ChatConnectionInterface && $conversationScope !== null
            ? $this->central->requestChat($payload, $conversationScope)
            : $this->central->request('chat', $payload);
        return match ($result['status'] ?? null) {
            'ok' => $this->response($result['data']['text'] ?? null),
            'connection_changed' => throw new ProviderException(ProviderException::STALE_CONVERSATION),
            'offline' => throw new ProviderException(ProviderException::SHARED_ACCESS),
            'unauthorized', 'forbidden' => throw new ProviderException(ProviderException::SHARED_DENIED),
            'conflict' => throw new ProviderException(ProviderException::SHARED_REPEAT),
            'rate_limited' => throw new ProviderException(ProviderException::SHARED_RATE_LIMIT),
            'quota_exhausted' => throw new ProviderException(ProviderException::SHARED_QUOTA),
            'timeout' => throw new ProviderException(ProviderException::SHARED_TIMEOUT),
            'incomplete_reply' => throw new ProviderException(ProviderException::SHARED_INCOMPLETE),
            'unavailable', 'not_found' => throw new ProviderException(ProviderException::SHARED_UNAVAILABLE),
            default => throw new ProviderException(ProviderException::INVALID_RESPONSE)
        };
    }

    private function response(mixed $content): string
    {
        if (!is_string($content) || strlen($content) > 65536 || !json_decode($content, false, 32) instanceof \stdClass) {
            throw new ProviderException(ProviderException::INVALID_RESPONSE);
        }
        return $content;
    }
}
