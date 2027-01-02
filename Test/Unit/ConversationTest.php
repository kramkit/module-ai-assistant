<?php
declare(strict_types=1);

namespace KramKit\AiAssistant\Test\Unit;

use KramKit\AiAssistant\Api\CentralInterface;
use KramKit\AiAssistant\Model\Access;
use KramKit\AiAssistant\Model\Action\Engine;
use KramKit\AiAssistant\Model\Conversation;
use KramKit\AiAssistant\Model\Knowledge;
use KramKit\AiAssistant\Model\Proposal;
use KramKit\AiAssistant\Model\Provider\Router;
use KramKit\AiAssistant\Model\SafeText;
use KramKit\AiAssistant\Model\StoreProfile;
use Magento\Backend\Model\Auth\Session;
use Magento\User\Model\User;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class ConversationTest extends TestCase
{
    private const PAGE = [
        'page' => 'system_config',
        'module' => 'KramKit_FreeGift',
        'scope' => 'stores',
        'scope_id' => 2,
    ];
    private const TOKEN = 'test-page-token';
    private const ROUTE = 'test-provider-route';

    private Router&MockObject $router;
    private Engine&MockObject $engine;
    private Conversation $conversation;

    protected function setUp(): void
    {
        parent::setUp();

        $user = $this->createStub(User::class);
        $user->method('getInterfaceLocale')->willReturn('en_US');
        $session = $this->createStub(Session::class);
        $memory = [];
        $session->method('getData')->willReturnCallback(static function (string $key) use (&$memory): array {
            return $memory[$key] ?? [];
        });
        $session->method('__call')->willReturnCallback(
            static function (string $method, array $arguments) use ($user, &$memory) {
                if ($method === 'getUser') {
                    return $user;
                }
                self::assertSame('setData', $method);
                self::assertSame('kramkit_assistant_turns', $arguments[0]);
                $memory[$arguments[0]] = $arguments[1];
                return null;
            }
        );

        $access = $this->createStub(Access::class);
        $access->method('allowed')->willReturnMap([['apply', true]]);
        $central = $this->createStub(CentralInterface::class);
        $central->method('inventory')->willReturn([self::PAGE['module'] => '2.0.1']);
        $this->router = $this->createMock(Router::class);
        $this->router->method('conversationScope')->willReturn(self::ROUTE);
        $this->engine = $this->createMock(Engine::class);
        $this->engine->expects(self::never())->method('apply');
        $knowledge = $this->createStub(Knowledge::class);
        $knowledge->method('lookup')->willReturnCallback(static fn (string $question, string $module) => [
            'module' => str_contains($question, 'Product Feed') ? 'KramKit_ProductFeed' : $module,
            'items' => $question === 'Free Gift?' ? [
                ['kind' => 'guide', 'title' => 'Guide', 'text' => "Changes\nNew display options.", 'score' => 4],
                ['kind' => 'current', 'title' => 'Overview', 'text' => 'General product details.'],
            ] : [],
        ]);
        $this->conversation = new Conversation(
            $session,
            $access,
            $central,
            $knowledge,
            $this->createStub(StoreProfile::class),
            new Proposal(),
            $this->router,
            $this->engine,
            new SafeText(),
        );
    }

    public function testAskingAboutAnotherModuleKeepsFollowUpsReadOnly(): void
    {
        $this->engine->expects(self::never())->method('capabilities');
        $this->router->expects(self::exactly(2))->method('complete')->willReturnCallback(
            static function (array $messages, array $schema): string {
                $request = json_decode($messages[array_key_last($messages)]['content'], true, 512, JSON_THROW_ON_ERROR);
                self::assertSame('KramKit_ProductFeed', $request['context']['module']);
                self::assertSame([], $request['context']['fields']);
                self::assertArrayNotHasKey('changes', $schema['properties']);
                return '{"decision":"answer","answer":"Open the profile."}';
            }
        );
        foreach (['How do I set up Product Feed?', 'And how do I test it?'] as $question) {
            self::assertNull($this->conversation->ask(self::PAGE, self::TOKEN, $question)['plan']);
        }
    }

    #[DataProvider('localeCases')]
    public function testActiveAdminLocaleIsUsedForContextAndGateway(?string $active, string $expected): void
    {
        $this->engine->method('capabilities')->willReturn(self::capabilities(false));
        $this->router->expects(self::once())->method('complete')->willReturnCallback(
            static function (array $messages, array $schema, ?string $route, ?string $locale) use ($expected): string {
                self::assertSame($expected, $locale);
                $request = json_decode($messages[array_key_last($messages)]['content'], true, 512, JSON_THROW_ON_ERROR);
                self::assertSame($expected, $request['context']['locale']);
                [$notes, $summary] = $request['context']['evidence'];
                self::assertSame('2.0.1', $notes['release']);
                self::assertSame("Release notes for 2.0.1\nNew display options.", $notes['text']);
                self::assertArrayNotHasKey('score', $notes);
                self::assertArrayNotHasKey('release', $summary);
                self::assertSame('Free Gift?', $request['question']);
                return '{"decision":"answer","answer":"Product overview.","changes":[]}';
            }
        );
        $reply = $this->conversation->ask(self::PAGE, self::TOKEN, 'Free Gift?', $active);
        self::assertNull($reply['plan']);
    }

    public static function localeCases(): array
    {
        return [
            'session overrides profile' => ['de_DE', 'de_DE'],
            'regional code' => ['pt-PT', 'pt_PT'],
            'language only' => ['fr', 'fr'],
            'absent locale' => [null, 'en_US'],
            'malformed locale' => ["de_DE\nextra text", 'en_US'],
        ];
    }

    public function testSwitchingTheQuestionLanguageKeepsTheLatestTextAndDefaultSeparate(): void
    {
        $this->engine->method('capabilities')->willReturn(self::capabilities(false));
        $calls = self::exactly(3);
        $this->router->expects($calls)->method('complete')->willReturnCallback(
            static function (array $messages, array $schema, ?string $route, ?string $locale) use ($calls): string {
                $index = $calls->numberOfInvocations() - 1;
                $request = json_decode($messages[array_key_last($messages)]['content'], true, 512, JSON_THROW_ON_ERROR);
                self::assertSame('en_US', $locale);
                self::assertSame('en_US', $request['context']['locale']);
                self::assertSame(['Free Gift?', '¿Y en el carrito?', 'What about checkout?'][$index], $request['question']);
                self::assertCount(2 + 2 * $index, $messages);
                if ($index === 2) {
                    self::assertSame('¿Y en el carrito?', $messages[3]['content']);
                }
                return '{"decision":"answer","answer":"Example reply.","changes":[]}';
            }
        );
        foreach (['Free Gift?', '¿Y en el carrito?', 'What about checkout?'] as $question) {
            $this->conversation->ask(self::PAGE, self::TOKEN, $question, 'en_US');
        }
    }

    public function testClarificationKeepsFocusedHistoryAndFollowUpUsesCurrentCapabilities(): void
    {
        $initialQuestion = 'Enable the gift preview.';
        $clarification = 'Should I enable the cart or product gift preview?';
        $followUp = 'Enable it on the cart.';
        $proposal = 'Enable the cart gift preview for this store view.';
        $initialCapabilities = self::capabilities(true);
        $currentCapabilities = self::capabilities(false);
        $plan = ['id' => 'test-plan', 'status' => 'pending'];

        $this->engine->expects(self::exactly(2))->method('capabilities')
            ->with(self::PAGE['module'], self::PAGE['scope'], self::PAGE['scope_id'])
            ->willReturnOnConsecutiveCalls($initialCapabilities, $currentCapabilities);
        $this->engine->expects(self::once())->method('preview')
            ->with(self::PAGE['module'], self::PAGE['scope'], self::PAGE['scope_id'], ['cart' => true], $currentCapabilities)
            ->willReturn($plan);

        $calls = self::exactly(2);
        $this->router->expects($calls)->method('complete')->willReturnCallback(
            static function (array $messages, array $schema, ?string $route) use (
                $calls,
                $initialQuestion,
                $clarification,
                $followUp,
                $proposal,
            ): string {
                self::assertSame(self::ROUTE, $route);
                self::assertSame(['answer', 'clarify', 'propose'], $schema['properties']['decision']['enum']);
                self::assertContains('decision', $schema['required']);
                self::assertSame('system', $messages[0]['role']);
                $request = $messages[array_key_last($messages)];
                self::assertSame('user', $request['role']);
                $content = json_decode($request['content'], true, 512, JSON_THROW_ON_ERROR);
                $writableFields = $schema['properties']['changes']['items']['properties']['field']['enum'];

                if ($calls->numberOfInvocations() === 1) {
                    self::assertCount(2, $messages);
                    self::assertSame($initialQuestion, $content['question']);
                    self::assertSame(['cart', 'product'], $writableFields);
                    return json_encode(
                        ['decision' => 'clarify', 'answer' => $clarification, 'changes' => []],
                        JSON_THROW_ON_ERROR,
                    );
                }

                self::assertCount(4, $messages);
                self::assertSame([
                    ['role' => 'user', 'content' => $initialQuestion],
                    ['role' => 'assistant', 'content' => $clarification],
                ], array_slice($messages, 1, 2));
                self::assertSame($followUp, $content['question']);
                self::assertSame(['cart'], $writableFields);
                self::assertFalse($content['context']['fields']['cart']['value']);
                return json_encode([
                    'decision' => 'propose',
                    'answer' => $proposal,
                    'changes' => [['field' => 'cart', 'value' => true]],
                ], JSON_THROW_ON_ERROR);
            }
        );

        $first = $this->conversation->ask(self::PAGE, self::TOKEN, $initialQuestion);
        self::assertSame('clarify', $first['decision']);
        self::assertSame($clarification, $first['answer']);
        self::assertNull($first['plan']);

        $second = $this->conversation->ask(self::PAGE, self::TOKEN, $followUp);
        self::assertSame('propose', $second['decision']);
        self::assertSame($proposal, $second['answer']);
        self::assertSame($plan, $second['plan']);
        self::assertSame([], $second['items']);
    }

    #[DataProvider('repliesWithoutPreview')]
    public function testResponsesWithoutActionableProposalsNeverPreview(
        string $decision,
        string $answer,
        array $changes,
        string $expectedDecision,
    ): void {
        $this->engine->expects(self::once())->method('capabilities')->willReturn(self::capabilities(false));
        $this->engine->expects(self::never())->method('preview');
        $this->router->expects(self::once())->method('complete')->willReturn(json_encode([
            'decision' => $decision,
            'answer' => $answer,
            'changes' => $changes,
        ], JSON_THROW_ON_ERROR));

        $reply = $this->conversation->ask(self::PAGE, self::TOKEN, 'Tell me about the gift preview.');

        self::assertSame($expectedDecision, $reply['decision']);
        self::assertSame($answer, $reply['answer']);
        self::assertNull($reply['plan']);
        self::assertSame([], $reply['items']);
    }

    public static function repliesWithoutPreview(): array
    {
        $enableCart = [['field' => 'cart', 'value' => true]];
        return [
            'answer' => ['answer', 'The gift preview can appear in the cart.', [], 'answer'],
            'clarification with edits' => ['clarify', 'Which gift preview should I enable?', $enableCart, 'clarify'],
            'proposal phrased as a question' => ['propose', 'Should I enable the cart preview?', $enableCart, 'clarify'],
        ];
    }

    private static function capabilities(bool $productWritable): array
    {
        return [
            'module' => self::PAGE['module'],
            'scope' => self::PAGE['scope'],
            'scope_id' => self::PAGE['scope_id'],
            'schema' => ['properties' => [
                'cart' => ['type' => 'boolean', 'title' => 'Cart preview'],
                'product' => ['type' => 'boolean', 'title' => 'Product preview'],
            ]],
            'current' => [
                'cart' => ['value' => false, 'inherited' => true, 'writable' => true],
                'product' => ['value' => false, 'inherited' => true, 'writable' => $productWritable],
            ],
        ];
    }
}
