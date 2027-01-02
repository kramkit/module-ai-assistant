<?php
declare(strict_types=1);

namespace KramKit\AiAssistant\Test\Unit;

use KramKit\AiAssistant\Api\CentralInterface;
use KramKit\AiAssistant\Model\Knowledge;
use KramKit\AiAssistant\Model\Proposal;
use KramKit\AiAssistant\Model\RecommendationPolicy;
use KramKit\AiAssistant\Model\SafeText;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Module\Dir\Reader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class BoundariesTest extends TestCase
{
    public function testChangesAreConstrainedByWritableAliases(): void
    {
        $parser = new Proposal();
        $schema = $parser->schema([
            'schema' => ['properties' => (object)[
                'cart' => ['type' => 'boolean'], 'product' => ['type' => 'boolean'],
            ]],
            'current' => ['cart' => ['writable' => true, 'value' => true], 'product' => ['writable' => false, 'value' => false]],
        ]);
        self::assertSame(['cart'], $schema['properties']['changes']['items']['properties']['field']['enum']);
        $result = $parser->parse('{"decision":"propose","answer":"Prüfen","changes":[{"field":"cart","value":false}]}', $schema);
        self::assertSame(['cart' => false], $result['changes']);
        self::assertSame('Prüfen', $result['answer']);
        self::assertSame('propose', $result['decision']);
        self::assertSame(['decision', 'answer'], $parser->schema([])['required']);
        self::assertSame(['answer', 'clarify'], $parser->schema([])['properties']['decision']['enum']);
    }

    public function testAnUnknownValueIsReadOnlyAndAnIncompleteClarificationGetsALocalQuestion(): void
    {
        $parser = new Proposal();
        $schema = $parser->schema([
            'schema' => ['properties' => ['cart' => ['type' => 'boolean']]],
            'current' => ['cart' => ['writable' => true]],
        ]);
        self::assertArrayNotHasKey('changes', $schema['properties']);
        $result = $parser->parse('{"decision":"clarify","answer":"More details needed."}', $schema);
        self::assertSame('clarify', $result['decision']);
        self::assertStringStartsWith('More details needed.', $result['answer']);
        self::assertStringEndsWith('?', $result['answer']);
        self::assertSame([], $result['changes']);
    }

    public function testAClarificationRetainsTheExplanationAndNeverCreatesAPartialEdit(): void
    {
        $parser = new Proposal();
        $schema = $parser->schema([
            'schema' => ['properties' => ['cart' => ['type' => 'boolean']]],
            'current' => ['cart' => ['writable' => true, 'value' => true]],
        ]);
        $reason = 'These settings cannot enable guest checkout.';
        $reply = ['decision' => 'clarify', 'answer' => $reason, 'changes' => []];
        $parsed = $parser->parse(json_encode($reply, JSON_THROW_ON_ERROR), $schema);
        self::assertStringStartsWith($reason, $parsed['answer']);
        self::assertStringEndsWith('?', $parsed['answer']);
        self::assertSame([], $parsed['changes']);
        $reply['changes'][] = ['field' => 'cart', 'value' => false];
        $parsed = $parser->parse(json_encode($reply, JSON_THROW_ON_ERROR), $schema);
        self::assertSame([], $parsed['changes']);
        self::assertStringNotContainsString($reason, $parsed['answer']);
    }

    #[DataProvider('invalidProposals')]
    public function testRejectsUntrustedOperations(string $json): void
    {
        $parser = new Proposal();
        $schema = $parser->schema([
            'schema' => ['properties' => ['cart' => ['type' => 'boolean']]],
            'current' => ['cart' => ['writable' => true, 'value' => true]],
        ]);
        $this->expectException(LocalizedException::class);
        $parser->parse($json, $schema);
    }

    public static function invalidProposals(): array
    {
        return [
            ['{"decision":"answer","answer":"override","changes":[],"action":"apply"}'],
            ['{"decision":"propose","answer":"Empty plan.","changes":[]}'],
            ['{"decision":"answer","answer":"Advice.","changes":[{"field":"cart","value":true}]}'],
            ['{"decision":"apply","answer":"Apply.","changes":[{"field":"cart","value":true}]}'],
            ['{"answer":"No decision.","changes":[{"field":"cart","value":true}]}'],
            ['{"decision":"propose","answer":"override","changes":[{"field":"web/secure/base_url","value":true}]}'],
            ['{"decision":"propose","answer":"bad","changes":[{"field":"cart","value":1}]}'],
            ['{"decision":"propose","answer":"bad","changes":[{"field":"cart","value":true},{"field":"cart","value":false}]}'],
            ['{"decision":"propose","answer":"bad","changes":[{"field":"cart","value":false,"scope":"default"}]}'],
            ['{"decision":"propose","answer":"bad","changes":{}}'],
            ['{"decision":"propose","answer":"bad","changes":[],"shell":"something"}'],
            ['broken'],
        ];
    }

    #[DataProvider('sensitive')]
    public function testInputGuards(string $text): void
    {
        $this->expectException(LocalizedException::class);
        (new SafeText())->input($text);
    }

    public static function sensitive(): array
    {
        return [
            ['Use a@example.org'],
            ['password: hidden'],
            ['Authorization: Bearer example'],
            ['https://example.org/secret'],
            ['192.0.2.2'],
            ['+44 20 5555 0146'],
            ['<script>untrusted</script>'],
            ['sk-testonly'],
            ['Cookie: consent=private'],
            ['Cookie Consent = private'],
            ['Cookie Consent and password: hidden'],
            ['kramkit/module-cookie-consent-extra'],
            ['KramKit_UnknownLongModuleIdentifier'],
            ['kramkit/module-cookie-consent ' . '1234abcdefghijklmnopqrstuvwx'],
            ['secret: kramkit/module-cookie-consent'],
        ];
    }

    public function testKnowledgeFiltersWrongVersionAndInstalledProducts(): void
    {
        $central = $this->createStub(CentralInterface::class);
        $central->method('catalog')->willReturn([
            'version' => 3,
            'products' => [
                ['module' => 'KramKit_Existing', 'name' => 'Gift one', 'summary' => 'Gift', 'url' => null],
                ['module' => 'KramKit_Other', 'name' => 'Gift two', 'summary' => 'Gift', 'url' => 'https://invalid.example/'],
            ],
            'services' => [],
            'documents' => [
                ['module' => 'KramKit_Test', 'versions' => ['2.0.0'], 'title' => 'Gift', 'body' => 'Show gifts',
                    'url' => 'https://docs.kramkit.com/gifts/'],
                ['module' => 'KramKit_Test', 'versions' => ['1.0.0'], 'title' => 'Old', 'body' => 'Gift',
                    'url' => 'https://docs.kramkit.com/old/'],
            ],
        ]);
        $knowledge = new Knowledge($central, $this->createStub(Reader::class), new SafeText());
        $items = $knowledge->search('gift', 'KramKit_Test', ['KramKit_Test' => '2.0.0', 'KramKit_Existing' => null]);
        self::assertSame(['Gift', 'Gift two'], array_column($items, 'title'));
        self::assertNull($items[1]['url']);
        self::assertSame('https://docs.kramkit.com/gifts/', $items[0]['url']);
        $items = $knowledge->search('gift', 'KramKit_Test', ['KramKit_Test' => null, 'KramKit_Existing' => null]);
        self::assertSame(['Gift two'], array_column($items, 'title'));
    }

    public function testBundledGuidesMatchOnlyInstalledVersionsAcrossAdminPages(): void
    {
        $dir = dirname(__DIR__, 2) . '/etc';
        $reader = $this->createStub(Reader::class);
        $reader->method('getModuleDir')->willReturn($dir);
        $central = $this->createStub(CentralInterface::class);
        $central->method('catalog')->willReturn([
            'version' => null, 'products' => [], 'documents' => [], 'services' => [],
        ]);
        $knowledge = new Knowledge($central, $reader, new SafeText());
        $products = json_decode(file_get_contents($dir . '/products.json'), true, 8, JSON_THROW_ON_ERROR);
        $guides = json_decode(file_get_contents($dir . '/guides.json'), true, 8, JSON_THROW_ON_ERROR);
        $versions = [];
        foreach ($guides as $guide) {
            foreach ($guide['versions'] as $version) {
                $versions[$guide['module']][$version] = $guide['url'];
            }
        }
        foreach ([
            'KramKit_CronQueueManager' => '1.1.0',
            'KramKit_EuProductSafety' => '1.3.0',
            'KramKit_EuProductSafetyFeed' => '1.3.0',
            'KramKit_ProductAlerts' => '1.0.1',
            'KramKit_ProductGrid' => '1.0.0',
            'KramKit_ProductReviews' => '1.3.0',
            'KramKit_ShippingTableRates' => '1.0.0',
            'KramKit_UrlRewriteRepair' => '1.1.0',
        ] as $module => $stable) {
            self::assertArrayHasKey($stable, $versions[$module], $module);
            $candidate = $stable . ($module === 'KramKit_ProductGrid' ? '-rc.2' : '-rc.1');
            self::assertArrayHasKey($candidate, $versions[$module], $module);
        }
        foreach ($products as $entry) {
            $module = $entry['module'];
            self::assertArrayHasKey($module, $versions);
            foreach ($versions[$module] as $version => $url) {
                $installed = [$module => $version];
                $expected = str_contains($entry['url'], '#') ? $entry['url'] : $entry['url'] . "knowledge/$version/";
                self::assertSame($expected, $url, $module);
                foreach (['module', 'name', 'package'] as $field) {
                    $query = 'How do I configure ' . $entry[$field] . '?';
                    self::assertSame($query, (new SafeText())->input($query));
                    $lookup = $knowledge->lookup($query, 'KramKit_AiAssistant', $installed);
                    self::assertSame($module, $lookup['module']);
                    $links = array_column($lookup['items'], 'url', 'kind');
                    self::assertSame($entry['url'], $links['current'], $module);
                    self::assertSame($expected, $links['guide'], $module);
                }
                $follow = $knowledge->search('What should I check next?', $module, $installed);
                self::assertSame($expected, array_column($follow, 'url', 'kind')['guide'], $module);
            }
            $query = 'How do I configure ' . $entry['package'] . '?';
            foreach ([null, '999.0.0'] as $other) {
                $items = $knowledge->search($query, '', [$module => $other]);
                self::assertNotContains('guide', array_column($items, 'kind'), $module);
            }
        }
        $installed = ['KramKit_FreeGift' => '2.2.0', 'KramKit_EuPriceHistory' => '1.5.0'];
        $lookup = $knowledge->lookup('How do I configure EU Price History?', 'KramKit_FreeGift', $installed);
        self::assertSame('KramKit_EuPriceHistory', $lookup['module']);
        self::assertStringContainsString('Stores → Configuration', $lookup['items'][0]['text']);
        foreach ([
            'KramKit_FreeGift' => 'Hide the reward picker at checkout.',
            'KramKit_Checkout' => 'Hide the optional checkout fields.',
            'KramKit_GoogleAnalytics' => 'Show purchase delivery in the order grid.',
            'KramKit_CheckoutStripe' => 'Show the payment guidance at checkout.',
        ] as $module => $question) {
            self::assertSame($module, $knowledge->lookup($question, $module, $installed)['module']);
        }
    }

    public function testNameOnlyAndNonMatchingFollowUpRetainExactSetupAndVerification(): void
    {
        $central = $this->createStub(CentralInterface::class);
        $central->method('catalog')->willReturn([
            'version' => 3, 'services' => [],
            'products' => [['module' => 'KramKit_Blog', 'name' => 'Blog', 'summary' => 'Publish articles.']],
            'documents' => [[
                'module' => 'KramKit_Blog', 'versions' => ['1.3.1'], 'title' => 'Blog',
                'body' => "Overview\nBlog articles\n\nConfiguration\nReview optional email delivery first."
                    . "\n\nStores → Configuration → General → KramKit Blog"
                    . "\n\nVerification\nCheck the article listing.",
            ]],
        ]);
        $reader = $this->createStub(Reader::class);
        $reader->method('getModuleDir')->willReturn(dirname(__DIR__, 2) . '/etc');
        $knowledge = new Knowledge($central, $reader, new SafeText());
        foreach (['KramKit Blog?', 'And then?', 'How do I configure Blog?'] as $question) {
            $items = $knowledge->search($question, 'KramKit_Blog', ['KramKit_Blog' => '1.3.1']);
            $excerpts = implode("\n", array_column($items, 'text'));
            self::assertSame(1, substr_count($excerpts, 'General → KramKit Blog'));
            self::assertSame(1, substr_count($excerpts, 'Check the article listing.'));
            self::assertLessThanOrEqual(4, count($items));
        }
        $items = $knowledge->search('And then?', 'KramKit_Blog', ['KramKit_Blog' => '1.3.0']);
        self::assertNotContains('guide', array_column($items, 'kind'));
    }

    public function testOlderCatalogCanUseExactSetupGuideUntilPublishedSetupIsAvailable(): void
    {
        $dir = dirname(__DIR__, 2) . '/etc';
        $reader = $this->createStub(Reader::class);
        $reader->method('getModuleDir')->willReturn($dir);
        $central = $this->createStub(CentralInterface::class);
        $catalog = [
            'version' => 1, 'services' => [], 'documents' => [],
            'products' => json_decode(file_get_contents($dir . '/products.json'), true, 8, JSON_THROW_ON_ERROR),
        ];
        $module = 'KramKit_CheckoutStripe';
        $version = '0.1.0-rc.1';
        $updated = $catalog;
        $updated['documents'][] = [
            'module' => $module, 'versions' => [$version], 'title' => 'Stripe Checkout',
            'body' => "Overview\nStripe Checkout\n\nConfiguration\nUpdated setup advice.",
        ];
        $central->method('catalog')->willReturn($catalog, $catalog, $updated);
        $knowledge = new Knowledge($central, $reader, new SafeText());
        $query = 'How do I configure stripe checkout?';
        $items = $knowledge->search($query, 'KramKit_FreeGift', [$module => $version]);
        self::assertStringContainsString('one-time purchases', $items[0]['text']);
        $items = $knowledge->search($query, '', [$module => '1.0.0']);
        self::assertNotContains('guide', array_column($items, 'kind'));
        $items = $knowledge->search($query, '', [$module => $version]);
        self::assertStringContainsString('Updated setup advice.', $items[0]['text']);
        self::assertCount(1, array_filter($items, static fn ($item) => $item['kind'] === 'guide'));
    }

    public function testLocalCapsCannotBeRaisedByACampaign(): void
    {
        $policy = new RecommendationPolicy();
        $now = 1800000000;
        $offer = ['id' => 'gift', 'module' => 'KramKit_FreeGift', 'type' => 'product', 'local_score' => 96,
            'minimum_days' => 1, 'monthly_limit' => 90];
        $history = ['opt_in' => true, 'month_count' => 1, 'last_product' => $now - 14 * 86400];
        self::assertTrue($policy->eligible($offer, $history, [], $now));
        self::assertFalse($policy->eligible($offer, $history, [], $now - 1));
        self::assertFalse($policy->eligible($offer, $history, ['KramKit_FreeGift' => null], $now));
        foreach ([
            ['month_count' => 2], ['opt_in' => false], ['session_shown' => true],
            ['dismissed' => ['gift']], ['deferred_until' => $now + 1],
        ] as $block) {
            self::assertFalse($policy->eligible($offer, $block + $history, [], $now));
        }
        $service = ['type' => 'service'] + $offer;
        self::assertFalse($policy->eligible($service, ['last_service' => $now - 29 * 86400] + $history, [], $now));
        self::assertFalse($policy->eligible(['local_score' => 50] + $offer, $history, [], $now));
    }
}
