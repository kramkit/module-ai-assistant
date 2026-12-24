<?php
declare(strict_types=1);

namespace KramKit\AiAssistant\Test\Unit;

use KramKit\AiAssistant\Model\Access;
use KramKit\AiAssistant\Model\HealthGuidance;
use KramKit\AiAssistant\Model\LocalRecommendations;
use KramKit\AiAssistant\Model\RecommendationPolicy;
use Magento\Backend\Model\Auth\Session;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Module\Dir\Reader;
use PHPUnit\Framework\TestCase;

class HealthRecommendationsTest extends TestCase
{
    public function testGuidanceUsesOnlyVisibleEvidenceAndAllowedActions(): void
    {
        $now = strtotime('2026-12-23 12:00:00 UTC');
        $guidance = new HealthGuidance();
        $report = ['last_success_utc' => '2026-12-21 12:00:00', 'indexes' => ['price' => 'invalid'],
            'caches' => ['layout' => 'invalidated'], 'actions' => []];
        $items = $guidance->build($report, $now);
        self::assertCount(3, $items);
        self::assertStringContainsString('authorized administrator', $items[2]['next']);
        $report['actions'] = ['cache/layout'];
        self::assertStringContainsString('Review the cache clean', $guidance->build($report, $now)[2]['next']);
        $report = ['last_success_utc' => '2026-12-23 11:00:00', 'indexes' => [], 'caches' => [], 'actions' => []];
        self::assertSame([], $guidance->build($report, $now));
        $report['last_success_utc'] = '2026-12-24 11:00:00';
        self::assertStringContainsString('No reliable', $guidance->build($report, $now)[0]['evidence']);
    }

    public function testRecommendationsAreContextualAndExcludeInstalledProducts(): void
    {
        $reader = $this->createStub(Reader::class);
        $reader->method('getModuleDir')->willReturn(dirname(__DIR__, 2) . '/etc');
        $recommendations = new LocalRecommendations(
            $this->createStub(Access::class), $this->createStub(ResourceConnection::class),
            $this->createStub(Session::class), $reader, new RecommendationPolicy()
        );
        $installed = ['KramKit_Checkout' => '1'];
        self::assertSame('KramKit_CheckoutInsights', $recommendations->candidate('KramKit_Checkout', $installed)['module']);
        self::assertNull($recommendations->candidate('KramKit_Checkout', $installed + ['KramKit_CheckoutInsights' => '1']));
        self::assertNull($recommendations->candidate('KramKit_Checkout', []));
        self::assertNull($recommendations->candidate('KramKit_CheckoutStripe', $installed));
        self::assertNull($recommendations->offer('KramKit_Checkout', $installed));
    }
}
