<?php
declare(strict_types=1);

namespace KramKit\AiAssistant\Test\Unit\Provider;

use KramKit\AiAssistant\Api\CentralInterface;
use KramKit\AiAssistant\Api\ChatConnectionInterface;
use KramKit\AiAssistant\Api\Provider\AdapterInterface;
use KramKit\AiAssistant\Model\Provider\PersonalConfig;
use KramKit\AiAssistant\Model\Provider\ProviderException;
use KramKit\AiAssistant\Model\Provider\RequestGuard;
use KramKit\AiAssistant\Model\Provider\Router;
use KramKit\AiAssistant\Model\Provider\Settings;
use Magento\Framework\App\CacheInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\Lock\LockManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RouterTest extends TestCase
{
    private const CIPHERTEXT = '0:3:Y2lwaGVydGV4dA==';
    private const KEY = 'fixture-key';
    private const PERSONAL = ['mode' => 'personal', 'adapter' => 'openai', 'model' => 'test-model', 'api_key' => self::CIPHERTEXT];
    private const MESSAGES = [['role' => 'user', 'content' => '¿Puede ayudarme?']];
    private const SCHEMA = ['type' => 'object'];
    private const RESPONSE = '{"answer":"Oui.","changes":[]}';

    public function testPersonalCompletionUsesOnlyTheSelectedProvider(): void
    {
        $adapter = $this->createMock(AdapterInterface::class);
        $adapter->expects($this->once())->method('complete')->with(
            $this->callback(static fn(PersonalConfig $config): bool => $config->adapter === 'openai'
                && $config->model === 'test-model' && $config->key === self::KEY),
            self::MESSAGES,
            self::SCHEMA
        )->willReturn(self::RESPONSE);

        $router = $this->router(self::PERSONAL, $this->unusedCentral(), $adapter);
        $scope = $router->conversationScope();
        self::assertNotNull($scope);
        self::assertSame(self::RESPONSE, $router->complete(self::MESSAGES, self::SCHEMA, $scope));
    }

    public function testPersonalModeWillNotSendHistoryFromASharedConnection(): void
    {
        $adapter = $this->createMock(AdapterInterface::class);
        $adapter->expects($this->never())->method('complete');
        $router = $this->router(self::PERSONAL, $this->unusedCentral(), $adapter);

        $this->assertFailure(ProviderException::STALE_CONVERSATION, fn() => $router->complete(
            self::MESSAGES,
            self::SCHEMA,
            'previous-shared-connection'
        ));
    }

    #[DataProvider('rejectedSettings')]
    public function testSettingsFailClosedBeforeEitherRoute(array $settings, bool $enabled, string $reason): void
    {
        $adapter = $this->createMock(AdapterInterface::class);
        $adapter->expects($this->never())->method('complete');
        $router = $this->router($settings, $this->unusedCentral(), $adapter, enabled: $enabled);

        $this->assertFailure($reason, fn() => $router->complete(self::MESSAGES, self::SCHEMA));
    }

    public static function rejectedSettings(): array
    {
        return [
            'disabled' => [self::PERSONAL, false, ProviderException::DISABLED],
            'unknown mode' => [['mode' => 'unknown'], true, ProviderException::SETTINGS],
            'malformed mode' => [['mode' => ['shared']], true, ProviderException::SETTINGS],
            'saved key in explicit shared mode' => [['mode' => 'shared', 'api_key' => self::CIPHERTEXT], true, ProviderException::MODE_CONFLICT],
            'saved key in default shared mode' => [['api_key' => self::CIPHERTEXT], true, ProviderException::MODE_CONFLICT],
            'personal key missing' => [['api_key' => ''] + self::PERSONAL, true, ProviderException::KEY],
            'raw key in config' => [['api_key' => self::KEY] + self::PERSONAL, true, ProviderException::KEY],
            'unknown adapter' => [['adapter' => 'unknown'] + self::PERSONAL, true, ProviderException::SETTINGS]
        ];
    }

    #[DataProvider('personalFailures')]
    public function testPersonalFailuresNeverSendToCentral(string $reason): void
    {
        $adapter = $this->createMock(AdapterInterface::class);
        $adapter->expects($this->once())->method('complete')->willThrowException(new ProviderException($reason));
        $router = $this->router(self::PERSONAL, $this->unusedCentral(), $adapter);

        $this->assertFailure($reason, fn() => $router->complete(self::MESSAGES, self::SCHEMA));
    }

    public static function personalFailures(): array
    {
        return [
            'provider unavailable' => [ProviderException::UNAVAILABLE],
            'provider quota' => [ProviderException::QUOTA],
            'provider authorization' => [ProviderException::AUTHORIZATION]
        ];
    }

    public function testOfflineGatewayIsExplicitlyUnavailable(): void
    {
        $central = $this->createMock(CentralInterface::class);
        $central->expects($this->once())->method('connected')->willReturn(false);
        $central->expects($this->never())->method('request');
        $router = $this->router([], $central);

        $this->assertFailure(ProviderException::SHARED_ACCESS, fn() => $router->complete(self::MESSAGES, self::SCHEMA));
    }

    public function testGatewayReceivesOnlyMessagesAndSchema(): void
    {
        $central = $this->createMock(CentralInterface::class);
        $central->method('connected')->willReturn(true);
        $central->expects($this->once())->method('request')->with(
            'chat',
            ['messages' => self::MESSAGES, 'schema' => self::SCHEMA]
        )->willReturn(['status' => 'ok', 'data' => ['text' => self::RESPONSE]]);
        $router = $this->router(['model' => 'ignored-personal-model', 'adapter' => 'openai'], $central);

        self::assertNull($router->conversationScope());
        self::assertSame(self::RESPONSE, $router->complete(self::MESSAGES, self::SCHEMA));
    }

    public function testScopedGatewayCarriesTheAdminLocaleWithoutChangingTheQuestion(): void
    {
        $central = $this->createMock(ChatConnectionInterface::class);
        $central->expects(self::once())->method('requestChat')->with(
            ['messages' => self::MESSAGES, 'schema' => self::SCHEMA, 'locale' => 'fr_CA'],
            'shared-scope'
        )->willReturn(['status' => 'ok', 'data' => ['text' => self::RESPONSE]]);
        $router = $this->router([], $central);

        self::assertSame(self::RESPONSE, $router->complete(self::MESSAGES, self::SCHEMA, 'shared-scope', 'fr_CA'));
    }

    public function testScopedGatewayReceivesTheOriginalConversationIdentityForLockedValidation(): void
    {
        $central = $this->createMock(ChatConnectionInterface::class);
        $central->expects($this->once())->method('chatScope')->willReturn('previous-shared-connection');
        $central->expects($this->never())->method('connected');
        $central->expects($this->never())->method('request');
        $central->expects($this->once())->method('requestChat')->with(
            ['messages' => self::MESSAGES, 'schema' => self::SCHEMA],
            'previous-shared-connection'
        )->willReturn(['status' => 'connection_changed', 'data' => []]);
        $router = $this->router([], $central);
        $scope = $router->conversationScope();

        $this->assertFailure(
            ProviderException::STALE_CONVERSATION,
            fn() => $router->complete(self::MESSAGES, self::SCHEMA, $scope)
        );
    }

    #[DataProvider('gatewayFailures')]
    public function testGatewayFailuresDoNotTriggerOtherRoutesOrExposeBodies(string $status, string $reason): void
    {
        $central = $this->createMock(CentralInterface::class);
        $central->method('connected')->willReturn(true);
        $central->expects($this->once())->method('request')->willReturn([
            'status' => $status,
            'data' => ['text' => 'Unsafe upstream response']
        ]);
        $adapter = $this->createMock(AdapterInterface::class);
        $adapter->expects($this->never())->method('complete');
        $router = $this->router(['adapter' => 'openai'], $central, $adapter);

        $this->assertFailure($reason, fn() => $router->complete(self::MESSAGES, self::SCHEMA));
    }

    public static function gatewayFailures(): array
    {
        return [
            'expired between connection preflight and request' => ['offline', ProviderException::SHARED_ACCESS],
            'authorization' => ['unauthorized', ProviderException::SHARED_DENIED],
            'consent or plan eligibility' => ['forbidden', ProviderException::SHARED_DENIED],
            'output limit' => ['incomplete_reply', ProviderException::SHARED_INCOMPLETE],
            'timeout' => ['timeout', ProviderException::SHARED_TIMEOUT],
            'outage' => ['unavailable', ProviderException::SHARED_UNAVAILABLE],
            'missing gateway endpoint' => ['not_found', ProviderException::SHARED_UNAVAILABLE],
            'quota' => ['quota_exhausted', ProviderException::SHARED_QUOTA],
            'duplicate request' => ['conflict', ProviderException::SHARED_REPEAT],
            'throttle' => ['rate_limited', ProviderException::SHARED_RATE_LIMIT],
            'invalid response' => ['ok', ProviderException::INVALID_RESPONSE]
        ];
    }

    private function unusedCentral(): CentralInterface
    {
        $central = $this->createMock(CentralInterface::class);
        $central->expects($this->never())->method('connected');
        $central->expects($this->never())->method('request');
        return $central;
    }

    private function router(
        array $settings,
        CentralInterface $central,
        ?AdapterInterface $adapter = null,
        bool $enabled = true
    ): Router {
        $config = $this->createStub(ScopeConfigInterface::class);
        $config->method('getValue')->willReturnCallback(static fn(string $path) => $settings[basename($path)] ?? null);
        $config->method('isSetFlag')->willReturn($enabled);
        $encryptor = $this->createStub(EncryptorInterface::class);
        $encryptedKey = $settings['api_key'] ?? null;
        $encryptor->method('decrypt')->willReturnCallback(static function (string $value) use ($settings, $enabled, $encryptedKey): string {
            self::assertSame('personal', $settings['mode'] ?? null);
            self::assertTrue($enabled);
            self::assertSame(self::CIPHERTEXT, $encryptedKey);
            self::assertSame(self::CIPHERTEXT, $value);
            return self::KEY;
        });

        $cache = $this->createStub(CacheInterface::class);
        $cache->method('load')->willReturn(false);
        $cache->method('save')->willReturn(true);
        $locks = $this->createStub(LockManagerInterface::class);
        $locks->method('lock')->willReturn(true);
        $locks->method('unlock')->willReturn(true);

        return new Router(
            new Settings($config, $encryptor),
            $central,
            new RequestGuard($cache, $locks),
            $adapter === null ? [] : ['openai' => $adapter]
        );
    }

    private function assertFailure(string $reason, callable $action): void
    {
        try {
            $action();
            self::fail('Expected provider failure.');
        } catch (ProviderException $exception) {
            self::assertSame($reason, $exception->reason);
            self::assertStringNotContainsString(self::KEY, $exception->getMessage());
            self::assertStringNotContainsString('Unsafe upstream response', $exception->getMessage());
        }
    }
}
