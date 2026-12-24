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
