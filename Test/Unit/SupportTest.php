<?php
declare(strict_types=1);

namespace KramKit\AiAssistant\Test\Unit;

use KramKit\AiAssistant\Api\CentralInterface;
use KramKit\AiAssistant\Model\Access;
use KramKit\AiAssistant\Model\Action\Engine;
use KramKit\AiAssistant\Model\Diagnostics;
use KramKit\AiAssistant\Model\Knowledge;
use KramKit\AiAssistant\Model\Review;
use KramKit\AiAssistant\Model\SafeText;
use KramKit\AiAssistant\Model\Support;
use KramKit\AiAssistant\Model\TicketDiagnostics;
use Magento\Backend\Model\Auth\Session;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ProductMetadataInterface;
use Magento\Framework\App\State;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\View\Design\Theme\ThemeProviderInterface;
use Magento\Framework\View\Design\ThemeInterface;
use Magento\User\Model\User;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SupportTest extends TestCase
{
    private const PAGE = [
        'module' => 'KramKit_Blog', 'page' => 'adminhtml_system_config_edit', 'scope' => 'stores',
        'scope_id' => 3, 'owner' => 11, 'token' => 'private-page-token',
    ];
    private const REPORT = [
        'type' => 'bug_report', 'subject' => 'Missing gift', 'body' => 'My gift is missing.',
        'steps' => "Add a qualifying item.\nSwitch store views.", 'expected' => 'Show the gift.',
        'support_module' => 'KramKit_FreeGift', 'include_diagnostics' => true,
    ];

    private function support(
        bool $health = false,
        bool $cacheAccess = true,
        bool $legacy = false,
        bool $settings = false,
        bool $moduleAccess = true
    ): Support
    {
        $central = $this->createStub($legacy ? CentralInterface::class : ReportTransport::class);
        $central->method('inventory')->willReturn([
            'KramKit_Blog' => '1.3.1', 'KramKit_FreeGift' => '2.2.0', 'KramKit_Unknown' => null,
            'KramKit_Other' => 'dev-unverified', 'Vendor_Private' => '1.0.0',
        ]);
        if (!$legacy) {
            $central->method('supportsTicketDiagnostics')->willReturn(true);
        }
        $central->method('request')->willReturnCallback(static function ($operation, $payload) {
            return ['status' => 'ok', 'data' => ['operation' => $operation, 'payload' => $payload]];
        });
        $user = $this->createStub(User::class);
        $user->method('getId')->willReturn(11);
        $session = $this->createStub(Session::class);
        $memory = [];
        $session->method('__call')->willReturnCallback(static function ($name, $args) use (&$memory, $user) {
            if ($name === 'getUser') {
                return $user;
            }
            self::assertSame('setData', $name);
            $memory[$args[0]] = $args[1];
            return null;
        });
        $session->method('getData')->willReturnCallback(static function ($key, $clear) use (&$memory) {
            $value = $memory[$key] ?? null;
            if ($clear) {
                unset($memory[$key]);
            }
            return $value;
        });
        $crypto = $this->createStub(EncryptorInterface::class);
        $crypto->method('hash')->willReturn(str_repeat('a', 64));
        $platform = $this->createStub(ProductMetadataInterface::class);
        $platform->method('getVersion')->willReturn('2.4.7-p3');
        $platform->method('getEdition')->willReturn('Community');
        $state = $this->createStub(State::class);
        $state->method('getMode')->willReturn('production');
        $config = $this->createStub(ScopeConfigInterface::class);
        $config->method('getValue')->willReturnMap([
            ['general/locale/code', 'stores', 3, 'en_US'],
            ['currency/options/default', 'stores', 3, 'USD'],
            ['design/theme/theme_id', 'stores', 3, '5'],
        ]);
        $theme = $this->createStub(ThemeInterface::class);
        $theme->method('getArea')->willReturn('frontend');
        $theme->method('getThemePath')->willReturn('Magento/luma');
        $themes = $this->createStub(ThemeProviderInterface::class);
        $themes->method('getThemeById')->willReturn($theme);
        $access = $this->createStub(Access::class);
        $access->method('allowed')->willReturnMap([['diagnostics', $health], ['apply', $settings]]);
        $engine = $this->createMock(Engine::class);
        $engine->expects($settings ? self::once() : self::never())->method('capabilities')
            ->with('KramKit_FreeGift', 'stores', 3)
            ->willReturn(['current' => [
                'cart' => ['value' => false, 'rows' => ['private']],
                'product' => ['value' => true], 'label' => ['value' => 'private'],
                'internal/path' => ['value' => true],
            ]]);
        $engine->method('available')->willReturn($moduleAccess ? ['KramKit_FreeGift'] : []);
        $acl = $this->createStub(AuthorizationInterface::class);
        $acl->method('isAllowed')->willReturnCallback(
            static fn ($resource) => $resource !== 'Magento_Backend::cache' || $cacheAccess
        );
        $report = $this->createMock(Diagnostics::class);
        $report->expects($health ? self::once() : self::never())->method('report')->willReturn([
            'last_success_utc' => gmdate('Y-m-d H:i:s', time() - 100),
            'indexes' => ['catalog_product_price' => 'valid', 'customer_grid' => 'invalid'],
            'caches' => ['config' => 'enabled', 'layout' => 'private', 'other' => 'enabled'],
            'actions' => ['cache/config'], 'guidance' => ['private'],
        ]);
        return new Support(
            $central, new Review($session), new SafeText(), $session, $crypto, $platform,
            $this->createStub(Knowledge::class),
            new TicketDiagnostics($platform, $state, $config, $themes, $access, $acl, $report, $engine)
        );
    }

    public function testReviewFreezesTheSanitizedSnapshotAndCannotBeReused(): void
    {
        $support = $this->support(true, settings: true);
        $result = $support->preview(self::PAGE, self::REPORT + ['context' => ['magento' => '0.0.0']]);
        $draft = $result['preview'];
        self::assertSame('KramKit_FreeGift', $draft['context']['module']);
        self::assertSame('2.2.0', $draft['context']['version']);
        self::assertSame('2.4.7-p3', $draft['context']['magento']);
        self::assertSame([
            'modules' => ['KramKit_Blog' => '1.3.1', 'KramKit_FreeGift' => '2.2.0',
                'KramKit_Other' => null, 'KramKit_Unknown' => null],
            'php' => PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . '.' . PHP_RELEASE_VERSION,
            'mode' => 'production', 'scope' => 'stores', 'edition' => 'Community',
            'page' => 'adminhtml_system_config_edit', 'locale' => 'en_US', 'currency' => 'USD',
            'theme' => 'Magento/luma', 'settings' => ['cart' => false, 'product' => true],
            'cron' => 'recent', 'caches' => ['config' => 'enabled'],
            'indexes' => ['catalog_product_price' => 'valid'],
        ], $draft['context']['diagnostics']);
        $sent = $support->run('send', $result['review']);
        self::assertSame('ticket.create', $sent['operation']);
        self::assertSame(['actor' => str_repeat('a', 64)] + $draft + ['request_id' => $result['review']], $sent['payload']);
        $this->expectException(LocalizedException::class);
        $support->run('send', $result['review']);
    }

    public function testHealthNeedsAccessAndIsRecheckedAtSendTime(): void
    {
        $draft = $this->support()->preview(self::PAGE, self::REPORT)['preview'];
        self::assertArrayNotHasKey('cron', $draft['context']['diagnostics']);
        self::assertArrayNotHasKey('caches', $draft['context']['diagnostics']);
        self::assertArrayNotHasKey('settings', $draft['context']['diagnostics']);
        $support = $this->support(true, false);
        $review = $support->preview(self::PAGE, self::REPORT)['review'];
        $this->expectException(LocalizedException::class);
        $support->run('send', $review);
    }

    public function testModulePermissionIsCheckedAgainBeforeSharingSettings(): void
    {
        $support = $this->support(settings: true, moduleAccess: false);
        $review = $support->preview(self::PAGE, self::REPORT)['review'];
        $this->expectException(LocalizedException::class);
        $support->run('send', $review);
    }

    public function testNoSnapshotOnOptOutLegacyInputUnrelatedRequestsOrReplies(): void
    {
        $support = $this->support();
        foreach ([false, 'true', 1] as $value) {
            $draft = $support->preview(self::PAGE, ['include_diagnostics' => $value] + self::REPORT)['preview'];
            self::assertArrayNotHasKey('diagnostics', $draft['context']);
            self::assertSame(self::REPORT['steps'], $draft['steps']);
        }
        $basic = $support->preview(self::PAGE, ['type' => 'support', 'subject' => 'Help', 'body' => 'Hello'])['preview'];
        self::assertArrayNotHasKey('diagnostics', $basic['context']);
        foreach (['feature_request', 'service_request', 'custom_development'] as $type) {
            $draft = $support->preview(self::PAGE, ['type' => $type] + self::REPORT)['preview'];
            self::assertSame('KramKit_FreeGift', $draft['context']['module']);
            self::assertArrayNotHasKey('diagnostics', $draft['context']);
            self::assertArrayNotHasKey('steps', $draft);
            self::assertArrayNotHasKey('expected', $draft);
        }
        $reply = $support->preview(self::PAGE, ['id' => 'case_1'] + self::REPORT);
        self::assertSame(['body' => self::REPORT['body'], 'id' => 'case_1'], $reply['preview']);
    }

    public function testLegacyTransportCannotSilentlyDiscardDetails(): void
    {
        $support = $this->support(legacy: true);
        $review = $support->preview(self::PAGE, self::REPORT)['review'];
        $this->expectException(LocalizedException::class);
        $support->run('send', $review);
    }

    #[DataProvider('invalidDetails')]
    public function testRejectsUntrustedDetailsBeforeReview(array $changes): void
    {
        $this->expectException(LocalizedException::class);
        $this->support()->preview(self::PAGE, $changes + self::REPORT);
    }

    public static function invalidDetails(): array
    {
        return [
            [['support_module' => 'KramKit_NotInstalled']], [['steps' => 'password=hidden']],
            [['expected' => 'buyer@example.com']], [['steps' => str_repeat('x ', 601)]],
            [['expected' => str_repeat('x ', 401)]], [['steps' => ['extra']]],
        ];
    }
}

interface ReportTransport extends CentralInterface
{
    public function supportsTicketDiagnostics(): bool;
}
