<?php
declare(strict_types=1);

namespace KramKit\AiAssistant\Test\Unit\Provider;

use KramKit\AiAssistant\Api\Provider\TransportInterface;
use KramKit\AiAssistant\Model\Provider\AnthropicAdapter;
use KramKit\AiAssistant\Model\Provider\CloudflareAdapter;
use KramKit\AiAssistant\Model\Provider\GeminiAdapter;
use KramKit\AiAssistant\Model\Provider\OpenAiAdapter;
use KramKit\AiAssistant\Model\Provider\PersonalConfig;
use KramKit\AiAssistant\Model\Provider\ProviderException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AdapterTest extends TestCase
{
    private const MESSAGES = [
        ['role' => 'system', 'content' => 'Follow the configuration policy.'],
        ['role' => 'user', 'content' => '¿Puede ayudarme?'],
        ['role' => 'assistant', 'content' => 'Sí.'],
        ['role' => 'user', 'content' => 'Danke!']
    ];
    private const SCHEMA = [
        'type' => 'object',
        'properties' => ['answer' => ['type' => 'string']],
        'required' => ['answer'],
        'additionalProperties' => false
    ];
    private const ANSWER = '{"answer":"Sí."}';
    private const KEY = 'fixture-key';
    private const FUNCTION = 'kramkit_reply';

    #[DataProvider('compatibleRoutes')]
    public function testCompatibleAdaptersSendSchemaToTheCorrectEndpoint(string $name, string $endpoint): void
    {
        $transport = $this->createMock(TransportInterface::class);
        $transport->expects($this->once())->method('post')->with(
            $endpoint,
            ['Authorization' => 'Bearer ' . self::KEY],
            $this->callback(static fn(array $payload): bool => $payload['model'] === 'fixture-model'
                && $payload['messages'] === self::MESSAGES && $payload['stream'] === false
                && ($payload['max_completion_tokens'] ?? $payload['max_tokens']) === 4096
                && $payload['response_format'] === [
                    'type' => 'json_schema',
                    'json_schema' => ['name' => self::FUNCTION, 'strict' => true, 'schema' => self::SCHEMA]
                ] && ($payload['provider'] ?? []) === ($name === 'openrouter' ? ['require_parameters' => true] : []))
        )->willReturn(['choices' => [['finish_reason' => 'stop', 'message' => ['content' => self::ANSWER]]]]);

        $adapter = new OpenAiAdapter($transport);
        $config = $this->config($name);
        self::assertSame(self::ANSWER, $adapter->complete($config, self::MESSAGES, self::SCHEMA));
    }

    public static function compatibleRoutes(): array
    {
        return [
            'Groq' => ['groq', 'https://api.groq.com/openai/v1/chat/completions'],
            'OpenRouter' => ['openrouter', 'https://openrouter.ai/api/v1/chat/completions'],
            'OpenAI' => ['openai', 'https://api.openai.com/v1/chat/completions'],
            'compatible' => ['compatible', 'https://gateway.example.org/custom/chat/completions']
        ];
    }

    public function testOpenAiFunctionRequestsOneStrictNamedTool(): void
    {
        $transport = $this->createMock(TransportInterface::class);
        $transport->expects($this->once())->method('post')->with(
            'https://api.openai.com/v1/chat/completions',
            ['Authorization' => 'Bearer ' . self::KEY],
            $this->callback(static fn(array $payload): bool => $payload['parallel_tool_calls'] === false
                && $payload['tool_choice']['function']['name'] === self::FUNCTION
                && $payload['tools'][0]['function']['strict'] === true
                && $payload['tools'][0]['function']['parameters'] === self::SCHEMA)
        )->willReturn($this->toolResponse(self::FUNCTION));
        $adapter = new OpenAiAdapter($transport);

        self::assertSame(self::ANSWER, $adapter->complete($this->config('openai', 'function'), self::MESSAGES, self::SCHEMA));
    }

    public function testUnexpectedToolIsRejected(): void
    {
        $transport = $this->createStub(TransportInterface::class);
        $transport->method('post')->willReturn($this->toolResponse('different_function'));
        $this->expectException(ProviderException::class);
        (new OpenAiAdapter($transport))->complete($this->config('groq', 'function'), self::MESSAGES, self::SCHEMA);
    }

    public function testIncompleteOpenAiReplyIsRejectedEvenWithContent(): void
    {
        $transport = $this->createStub(TransportInterface::class);
        $transport->method('post')->willReturn(['choices' => [[
            'finish_reason' => 'length', 'message' => ['content' => self::ANSWER]
        ]]]);
        $this->expectException(ProviderException::class);
        (new OpenAiAdapter($transport))->complete($this->config('openai'), self::MESSAGES, self::SCHEMA);
    }

    public function testCloudflarePostsNativeSchemaAndAcceptsStructuredObject(): void
    {
        $account = str_repeat('ab', 16);
        $transport = $this->createMock(TransportInterface::class);
        $transport->expects($this->once())->method('post')->with(
            'https://api.cloudflare.com/client/v4/accounts/' . $account . '/ai/run/@cf/test/model',
            ['Authorization' => 'Bearer ' . self::KEY],
            $this->callback(static fn(array $payload): bool => $payload['messages'] === self::MESSAGES
                && $payload['response_format'] === ['type' => 'json_schema', 'json_schema' => self::SCHEMA])
        )->willReturn(['success' => true, 'result' => ['response' => ['answer' => 'Sí.']]]);

        $config = new PersonalConfig('cloudflare', '@cf/test/model', self::KEY, '', $account, 'json_schema');
        self::assertSame(self::ANSWER, (new CloudflareAdapter($transport))->complete($config, self::MESSAGES, self::SCHEMA));
    }

    public function testCloudflareRejectsUnsupportedModeBeforeTransport(): void
    {
        $transport = $this->createMock(TransportInterface::class);
        $transport->expects($this->never())->method('post');
        $config = new PersonalConfig('cloudflare', '@cf/test/model', self::KEY, '', str_repeat('ab', 16), 'function');
        $this->expectException(ProviderException::class);
        (new CloudflareAdapter($transport))->complete($config, self::MESSAGES, self::SCHEMA);
    }

    #[DataProvider('structuredModes')]
    public function testGeminiSeparatesSystemAndConversationAndReturnsStructuredReply(string $mode): void
    {
        $transport = $this->createMock(TransportInterface::class);
        $transport->expects($this->once())->method('post')->with(
            'https://generativelanguage.googleapis.com/v1beta/models/fixture-model:generateContent',
            ['x-goog-api-key' => self::KEY],
            $this->callback(static fn(array $payload): bool => $payload['systemInstruction']['parts'][0]['text'] === self::MESSAGES[0]['content']
                && array_column($payload['contents'], 'role') === ['user', 'model', 'user']
                && $payload['contents'][0]['parts'][0]['text'] === self::MESSAGES[1]['content']
                && ($mode === 'function' ? $payload['toolConfig']['functionCallingConfig']['allowedFunctionNames'] === [self::FUNCTION]
                    && $payload['tools'][0]['functionDeclarations'][0]['parametersJsonSchema'] === self::SCHEMA
                    : $payload['generationConfig']['responseMimeType'] === 'application/json'
                    && $payload['generationConfig']['responseJsonSchema'] === self::SCHEMA))
        )->willReturn(['candidates' => [[
            'finishReason' => 'STOP',
            'content' => ['parts' => [
                ['thought' => true, 'text' => 'Internal reasoning'],
                $mode === 'function' ? ['functionCall' => ['name' => self::FUNCTION, 'args' => ['answer' => 'Sí.']]]
                    : ['text' => self::ANSWER]
            ]]
        ]]]);

        $adapter = new GeminiAdapter($transport);
        self::assertSame(self::ANSWER, $adapter->complete($this->config('gemini', $mode), self::MESSAGES, self::SCHEMA));
    }

    #[DataProvider('structuredModes')]
    public function testAnthropicSuppliesSystemAndSelectedStructuredOutput(string $mode): void
    {
        $transport = $this->createMock(TransportInterface::class);
        $transport->expects($this->once())->method('post')->with(
            'https://api.anthropic.com/v1/messages',
            ['x-api-key' => self::KEY, 'anthropic-version' => '2023-06-01'],
            $this->callback(static fn(array $payload): bool => $payload['system'] === self::MESSAGES[0]['content']
                && $payload['messages'] === array_slice(self::MESSAGES, 1)
                && ($mode === 'function' ? $payload['tool_choice']['disable_parallel_tool_use'] === true
                    && $payload['tools'][0]['strict'] === true && $payload['tools'][0]['input_schema'] === self::SCHEMA
                    : $payload['output_config']['format'] === ['type' => 'json_schema', 'schema' => self::SCHEMA]))
        )->willReturn([
            'stop_reason' => $mode === 'function' ? 'tool_use' : 'end_turn',
            'content' => [$mode === 'function'
                ? ['type' => 'tool_use', 'name' => self::FUNCTION, 'input' => ['answer' => 'Sí.']]
                : ['type' => 'text', 'text' => self::ANSWER]]
        ]);

        $adapter = new AnthropicAdapter($transport);
        self::assertSame(self::ANSWER, $adapter->complete($this->config('anthropic', $mode), self::MESSAGES, self::SCHEMA));
    }

    public static function structuredModes(): array
    {
        return [['json_schema'], ['function']];
    }

    private function config(string $name, string $mode = 'json_schema'): PersonalConfig
    {
        return new PersonalConfig(
            $name,
            'fixture-model',
            self::KEY,
            'https://gateway.example.org/custom/chat/completions',
            '',
            $mode
        );
    }

    private function toolResponse(string $function): array
    {
        return ['choices' => [[
            'finish_reason' => 'tool_calls',
            'message' => ['tool_calls' => [[
                'type' => 'function',
                'function' => ['name' => $function, 'arguments' => self::ANSWER]
            ]]]
        ]]];
    }
}
