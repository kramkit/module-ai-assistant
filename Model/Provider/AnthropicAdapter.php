<?php
declare(strict_types=1);

namespace KramKit\AiAssistant\Model\Provider;

class AnthropicAdapter extends AbstractAdapter
{
    public function complete(PersonalConfig $config, array $messages, array $schema): string
    {
        [$system, $turns] = $this->conversation($messages, 'assistant');
        $request = ['model' => $config->model, 'messages' => $turns, 'max_tokens' => self::OUTPUT_TOKENS];
        if ($system !== '') {
            $request['system'] = $system;
        }
        if ($config->output === 'function') {
            $request['tools'] = [[
                'name' => self::REPLY_FUNCTION,
                'description' => self::REPLY_DESCRIPTION,
                'input_schema' => $schema,
                'strict' => true
            ]];
            $request['tool_choice'] = [
                'type' => 'tool',
                'name' => self::REPLY_FUNCTION,
                'disable_parallel_tool_use' => true
            ];
        } else {
            $request['output_config'] = ['format' => ['type' => 'json_schema', 'schema' => $schema]];
        }

        $response = $this->transport->post(
            'https://api.anthropic.com/v1/messages',
            ['x-api-key' => $config->key, 'anthropic-version' => '2023-06-01'],
            $request
        );
        $stop = $config->output === 'function' ? 'tool_use' : 'end_turn';
        $parts = $response['content'] ?? [];
        if (($response['stop_reason'] ?? null) !== $stop || !is_array($parts)) {
            throw new ProviderException(ProviderException::INVALID_RESPONSE);
        }
        $content = [];
        foreach ($parts as $part) {
            if ($config->output === 'function' && ($part['type'] ?? null) === 'tool_use') {
                if (($part['name'] ?? null) !== self::REPLY_FUNCTION) {
                    throw new ProviderException(ProviderException::INVALID_RESPONSE);
                }
                $content[] = $part['input'] ?? null;
            } elseif ($config->output === 'json_schema' && ($part['type'] ?? null) === 'text'
                && is_string($part['text'] ?? null)
            ) {
                $content[] = $part['text'];
            }
        }
        if ($config->output === 'function') {
            if (count($content) !== 1) {
                throw new ProviderException(ProviderException::INVALID_RESPONSE);
            }
            return $this->arguments($content[0]);
        }
        return $this->text(implode('', $content));
    }
}
