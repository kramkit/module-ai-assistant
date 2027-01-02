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
    private const GUIDE_MODULE = 'KramKit_FixtureGuide';
    private const GUIDE_PACKAGE = 'kramkit/module-fixture-guide';

    private ?string $guideFixtureDirectory = null;

    protected function tearDown(): void
    {
        if ($this->guideFixtureDirectory !== null) {
            $directory = $this->guideFixtureDirectory;
            $guide = $directory . '/etc/assistant-guide.json';
            if (is_file($guide)) {
                unlink($guide);
            }
            unlink($directory . '/composer.json');
            rmdir($directory . '/etc');
            rmdir($directory);
        }
        parent::tearDown();
    }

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
        $reader = $this->createStub(Reader::class);
        $reader->method('getModuleDir')->willReturn(dirname(__DIR__, 2) . '/etc');
        $knowledge = new Knowledge($central, $reader, new SafeText());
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
        foreach ([
            'KramKit_AiAssistant' => ['0.1.2', '0.1.3'],
            'KramKit_Core' => ['0.1.2'],
            'KramKit_AjaxCart' => ['1.3.1'],
            'KramKit_CompanyAccounts' => ['1.1.2'],
            'KramKit_ConfigurableProductMatrix' => ['1.0.1'],
            'KramKit_ProductReviews' => ['1.3.1'],
            'KramKit_RequestQuote' => ['1.0.4'],
        ] as $module => $releases) {
            foreach ($releases as $release) {
                self::assertArrayHasKey($release, $versions[$module], $module);
            }
        }
        foreach ($products as $entry) {
            $module = $entry['module'];
            self::assertArrayHasKey($module, $versions);
            foreach ($versions[$module] as $version => $url) {
                $installed = [$module => $version];
                if ($url !== null) {
                    $expected = str_contains($entry['url'], '#') ? $entry['url'] : $entry['url'] . "knowledge/$version/";
                    self::assertContains($url, [$expected, $entry['url']], $module);
                    self::assertSame($url, (new SafeText())->link($url), $module);
                }
                foreach (['module', 'name', 'package'] as $field) {
                    $query = 'How do I configure ' . $entry[$field] . '?';
                    self::assertSame($query, (new SafeText())->input($query));
                    $lookup = $knowledge->lookup($query, 'KramKit_AiAssistant', $installed);
                    self::assertSame($module, $lookup['module']);
                    $links = array_column($lookup['items'], 'url', 'kind');
                    self::assertArrayHasKey('current', $links, $module);
                    self::assertArrayHasKey('guide', $links, $module);
                    self::assertSame($entry['url'], $links['current'], $module);
                    self::assertSame($url, $links['guide'], $module);
                }
                $follow = $knowledge->search('What should I check next?', $module, $installed);
                $links = array_column($follow, 'url', 'kind');
                self::assertArrayHasKey('guide', $links, $module);
                self::assertSame($url, $links['guide'], $module);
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

    public function testTranslatedQuestionKeepsReleaseNotesWhenOnlyTheProductNameMatches(): void
    {
        $module = 'KramKit_Sample';
        $central = $this->createStub(CentralInterface::class);
        $central->method('catalog')->willReturn([
            'version' => 9, 'services' => [],
            'products' => [['module' => $module, 'name' => 'Sample Extension', 'summary' => 'General overview.']],
            'documents' => [[
                'module' => $module, 'versions' => ['1.0.1-rc.1'], 'title' => 'Sample Extension',
                'body' => "Overview\nGeneral introduction.\n\nConfiguration\nChoose a scope."
                    . "\n\nVerification\nCheck the result.\n\nChanges\nAdded a display option.",
            ]],
        ]);
        $reader = $this->createStub(Reader::class);
        $reader->method('getModuleDir')->willReturn(dirname(__DIR__, 2) . '/etc');
        $knowledge = new Knowledge($central, $reader, new SafeText());
        $items = $knowledge->search('Was ist neu in Sample Extension?', $module, [$module => '1.0.1-rc.1']);
        self::assertCount(4, $items);
        self::assertContains('current', array_column($items, 'kind'));
        $text = implode("\n", array_column($items, 'text'));
        self::assertStringContainsString('Choose a scope.', $text);
        self::assertStringContainsString('Check the result.', $text);
        self::assertStringContainsString('Added a display option.', $text);

        // A match in the overview must not evict the exact release notes.
        $specific = $knowledge->search('Introduction to Sample Extension', $module, [$module => '1.0.1-rc.1']);
        self::assertCount(4, $specific);
        self::assertStringContainsString('General introduction.', $specific[0]['text']);
        self::assertStringContainsString('Added a display option.', implode("\n", array_column($specific, 'text')));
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

    public function testSnapshotOmissionsKeepInstalledGuidesAndNeverReplaceMatchingReleaseNotes(): void
    {
        $central = $this->createStub(CentralInterface::class);
        $reader = $this->createMock(Reader::class);
        $reader->expects(self::exactly(2))->method('getModuleDir')->willReturn(dirname(__DIR__, 2) . '/etc');
        $module = 'KramKit_FreeGift';
        $installed = [$module => '2.2.0'];
        $empty = ['version' => 4, 'products' => [], 'services' => [], 'documents' => []];
        $updated = $empty;
        $updated['version'] = 5;
        $updated['products'][] = ['module' => $module, 'name' => 'Gift Campaigns', 'summary' => 'Select gifts.'];
        $updated['documents'] = [
            ['module' => $module, 'title' => 'Gift Campaigns', 'versions' => ['2.1.0'],
                'body' => "Changes\nObsolete note."],
            ['module' => $module, 'title' => 'Gift Campaigns', 'versions' => ['2.2.0'],
                'body' => "Overview\nCampaigns.\n\nConfiguration\nSelect a placement.\n\nVerification\nCheck a cart."
                    . "\n\nChanges\nNew placement controls."],
        ];
        $central->method('catalog')->willReturn($empty, $updated, $updated);
        $knowledge = new Knowledge($central, $reader, new SafeText());
        $labels = $knowledge->productLabels([$module]);
        self::assertSame('Free Gift', $labels[$module]);
        $local = $knowledge->lookup('Configure kramkit/module-free-gift', 'KramKit_Blog', $installed);
        self::assertSame($module, $local['module']);
        self::assertStringContainsString('Stores → Configuration', $local['items'][0]['text']);
        $latest = $knowledge->lookup('What changed in Free Gift?', 'KramKit_Core', $installed);
        self::assertSame($module, $latest['module']);
        self::assertStringContainsString('New placement controls.', $latest['items'][0]['text']);
        self::assertStringNotContainsString('Obsolete', implode(' ', array_column($latest['items'], 'text')));
        self::assertStringContainsString('Check a cart.', $knowledge->search('How do I test it?', $module, $installed)[0]['text']);
    }

    public function testPartialAddonSnapshotRetainsPublishedSetupAndAddsMissingLocalSections(): void
    {
        $reader = $this->createStub(Reader::class);
        $reader->method('getModuleDir')->willReturn(dirname(__DIR__, 2) . '/etc');
        $module = 'KramKit_CheckoutStripe';
        $version = '0.1.0-rc.2';
        $central = $this->createStub(CentralInterface::class);
        $central->method('catalog')->willReturn([
            'version' => 8, 'products' => [], 'services' => [],
            'documents' => [[
                'module' => $module, 'versions' => [$version], 'title' => 'Stripe Checkout',
                'body' => "Configuration\nReview the current sandbox setup.",
            ]],
        ]);
        $knowledge = new Knowledge($central, $reader, new SafeText());
        $items = $knowledge->search('What changed in Stripe Checkout?', '', [$module => $version]);
        self::assertStringStartsWith("Changes\n", $items[0]['text']);
        $evidence = implode("\n", array_column($items, 'text'));
        self::assertStringContainsString('Review the current sandbox setup.', $evidence);
        self::assertStringContainsString("Verification\n", $evidence);
        self::assertSame(1, substr_count($evidence, "Configuration\n"));
        self::assertCount(4, $items);
    }

    public function testInstalledGuideMatchesTheVersionAndFillsMissingPublishedSections(): void
    {
        $version = '1.2.0';
        $module = self::GUIDE_MODULE;
        $directory = $this->guideFixture(json_encode(self::moduleGuide(), JSON_THROW_ON_ERROR));
        $reader = $this->createMock(Reader::class);
        $reader->expects(self::exactly(2))->method('getModuleDir')->willReturnCallback(
            static function (string $type, string $owner) use ($directory, $module): string {
                if ($type === '') {
                    self::assertSame($module, $owner);
                    return $directory;
                }
                self::assertSame('KramKit_AiAssistant', $owner);
                return dirname(__DIR__, 2) . '/etc';
            }
        );
        $older = ['version' => 3, 'products' => [], 'documents' => [], 'services' => []];
        $newer = $older;
        $newer['version'] = 4;
        $newer['documents'][] = [
            'module' => $module, 'versions' => [$version], 'title' => 'Fixture Guide',
            'body' => "Configuration\nSelect the published test scope.",
        ];
        $central = $this->createStub(CentralInterface::class);
        $central->method('catalog')->willReturn($older, $older, $older, $older, $newer);
        $knowledge = new Knowledge($central, $reader, new SafeText());
        $query = 'How do I configure Fixture Guide?';

        $absent = $knowledge->lookup($query, '', []);
        self::assertSame('', $absent['module']);
        self::assertNotContains('Fixture Guide', array_column($absent['items'], 'title'));

        $known = $knowledge->lookup($query, '', [$module => $version]);
        self::assertSame($module, $known['module']);
        self::assertContains('current', array_column($known['items'], 'kind'));
        self::assertContains("Configuration\nSelect a synthetic setting.", array_column($known['items'], 'text'));
        self::assertSame([null], array_unique(array_column($known['items'], 'url')));
        self::assertSame([$module => 'Fixture Guide'], $knowledge->productLabels([$module]));
        foreach ([null, '1.2.1'] as $other) {
            $lookup = $knowledge->lookup('How do I configure Fixture Alias?', '', [$module => $other]);
            self::assertSame($module, $lookup['module']);
            self::assertContains('current', array_column($lookup['items'], 'kind'));
            self::assertNotContains('guide', array_column($lookup['items'], 'kind'));
        }
        $published = $knowledge->lookup($query, '', [$module => $version]);
        $excerpts = array_column($published['items'], 'text');
        self::assertContains("Configuration\nSelect the published test scope.", $excerpts);
        self::assertContains("Verification\nVerify the synthetic setting.", $excerpts);
        self::assertNotContains("Configuration\nSelect a synthetic setting.", $excerpts);
    }

    #[DataProvider('invalidInstalledGuideFiles')]
    public function testAnAbsentOrInvalidInstalledGuideCannotSelectAProduct(?string $contents): void
    {
        $directory = $this->guideFixture($contents);
        $reader = $this->createMock(Reader::class);
        $reader->expects(self::exactly(2))->method('getModuleDir')->willReturnCallback(
            static fn (string $type): string => $type === '' ? $directory : dirname(__DIR__, 2) . '/etc'
        );
        $central = $this->createStub(CentralInterface::class);
        $central->method('catalog')->willReturn([
            'version' => null, 'products' => [], 'documents' => [], 'services' => [],
        ]);
        $knowledge = new Knowledge($central, $reader, new SafeText());
        $module = self::GUIDE_MODULE;
        $installed = [$module => '1.2.0'];
        $lookup = $knowledge->lookup('How do I configure Fixture Guide?', '', $installed);
        self::assertSame('', $lookup['module']);
        self::assertNotContains('Fixture Guide', array_column($lookup['items'], 'title'));
        self::assertSame([$module => $module], $knowledge->productLabels([$module]));
    }

    public static function invalidInstalledGuideFiles(): array
    {
        $valid = self::moduleGuide();
        $cases = [
            'foreign product' => ['product' => ['module' => 'KramKit_Other']],
            'foreign package' => ['product' => ['package' => 'kramkit/module-other']],
            'foreign guide' => ['guides' => [['module' => 'KramKit_Other']]],
            'embedded link' => ['guides' => [['body' => 'Read [this](https://example.invalid/help).']]],
            'product link' => ['product' => ['url' => 'https://kramkit.com/']],
            'guide link' => ['guides' => [['url' => 'https://kramkit.com/']]],
            'range instead of exact version' => ['guides' => [['versions' => ['^1.2']]]],
            'wrong alias type' => ['product' => ['aliases' => 'Fixture Alias']],
        ];
        $files = ['missing file' => [null], 'malformed JSON' => ['{'], 'oversize file' => [str_repeat(' ', 65537)]];
        foreach ($cases as $name => $data) {
            $files[$name] = [json_encode(array_replace_recursive($valid, $data), JSON_THROW_ON_ERROR)];
        }
        return $files;
    }

    private static function moduleGuide(): array
    {
        return [
            'product' => [
                'module' => self::GUIDE_MODULE, 'package' => self::GUIDE_PACKAGE,
                'name' => 'Fixture Guide', 'summary' => 'Read synthetic settings.',
                'aliases' => ['Fixture Alias'], 'url' => null, 'guidance_only' => true,
            ],
            'guides' => [[
                'module' => self::GUIDE_MODULE, 'versions' => ['1.2.0'], 'title' => 'Fixture Guide',
                'body' => "Configuration\nSelect a synthetic setting.\n\nVerification\nVerify the synthetic setting.",
                'url' => null,
            ]],
        ];
    }

    private function guideFixture(?string $contents): string
    {
        $directory = sys_get_temp_dir() . '/' . bin2hex(random_bytes(8));
        mkdir($directory . '/etc', 0700, true);
        $this->guideFixtureDirectory = $directory;
        file_put_contents(
            $directory . '/composer.json',
            json_encode(['name' => self::GUIDE_PACKAGE], JSON_THROW_ON_ERROR)
        );
        if ($contents !== null) {
            file_put_contents($directory . '/etc/assistant-guide.json', $contents);
        }
        return $directory;
    }

    public function testOnlyCompletePublicIdentifiersFromSyncedProductsPassTheLengthCheck(): void
    {
        $central = $this->createStub(CentralInterface::class);
        $module = 'KramKit_ExampleExtendedIntegration';
        $package = 'kramkit/module-example-extended-integration';
        $central->method('catalog')->willReturn(['products' => [compact('module', 'package')]]);
        $safe = new SafeText();
        self::assertSame($module, $safe->input($module, central: $central));
        self::assertSame($package, $safe->input($package, central: $central));
        $this->expectException(LocalizedException::class);
        $safe->input($module . ' ' . $package . '-extra', central: $central);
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
