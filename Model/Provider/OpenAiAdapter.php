<?php
declare(strict_types=1);

namespace KramKit\AiAssistant\Model\Provider;

class OpenAiAdapter extends AbstractAdapter
{
    private const ENDPOINTS = [
        'openai' => 'https://api.openai.com/v1/chat/completions',
        'groq' => 'https://api.groq.com/openai/v1/chat/completions',
        'openrouter' => 'https://openrouter.ai/api/v1/chat/completions'
    ];

    public function complete(PersonalConfig $config, array $messages, array $schema): string
    {
        $endpoint = self::ENDPOINTS[$config->adapter] ?? '';
        if ($config->adapter === 'compatible') {
            $endpoint = $config->endpoint;
            if (!str_ends_with($endpoint, '/chat/completions')) {
                throw new ProviderException(ProviderException::ENDPOINT);
            }
        }
        $request = ['model' => $config->model, 'messages' => $messages, 'stream' => false];
        $tokenField = in_array($config->adapter, ['openai', 'groq'], true) ? 'max_completion_tokens' : 'max_tokens';
        $request[$tokenField] = self::OUTPUT_TOKENS;
        if ($config->adapter === 'openrouter') {
            $request['provider'] = ['require_parameters' => true];
        }

        if ($config->output === 'function') {
            $function = [
                'name' => self::REPLY_FUNCTION,
                'description' => self::REPLY_DESCRIPTION,
                'parameters' => $schema
            ];
            if ($config->adapter === 'openai') {
                $function['strict'] = true;
                $request['parallel_tool_calls'] = false;
            }
            $request['tools'] = [['type' => 'function', 'function' => $function]];
            $request['tool_choice'] = ['type' => 'function', 'function' => ['name' => self::REPLY_FUNCTION]];
        } else {
            $request['response_format'] = [
                'type' => 'json_schema',
                'json_schema' => ['name' => self::REPLY_FUNCTION, 'strict' => true, 'schema' => $schema]
            ];
        }

        $response = $this->transport->post($endpoint, ['Authorization' => 'Bearer ' . $config->key], $request);
        $choice = $response['choices'][0] ?? [];
        $message = $choice['message'] ?? [];
        if (isset($message['refusal'])) {
            throw new ProviderException(ProviderException::INVALID_RESPONSE);
        }
        if ($config->output === 'function') {
            $calls = $message['tool_calls'] ?? [];
            $function = $calls[0]['function'] ?? [];
            if (($choice['finish_reason'] ?? null) !== 'tool_calls' || !is_array($calls) || count($calls) !== 1
                || ($calls[0]['type'] ?? null) !== 'function' || ($function['name'] ?? null) !== self::REPLY_FUNCTION
            ) {
                throw new ProviderException(ProviderException::INVALID_RESPONSE);
            }
            return $this->text($function['arguments'] ?? null);
        }

        if (($choice['finish_reason'] ?? null) !== 'stop') {
            throw new ProviderException(ProviderException::INVALID_RESPONSE);
        }
        return $this->text($message['content'] ?? null);
    }
}
