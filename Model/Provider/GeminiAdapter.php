<?php
declare(strict_types=1);

namespace KramKit\AiAssistant\Model\Provider;

class GeminiAdapter extends AbstractAdapter
{
    public function complete(PersonalConfig $config, array $messages, array $schema): string
    {
        $model = str_starts_with($config->model, 'models/') ? substr($config->model, 7) : $config->model;
        if (!preg_match('/\A[a-zA-Z0-9][a-zA-Z0-9._-]*\z/', $model)) {
            throw new ProviderException(ProviderException::SETTINGS);
        }

        [$system, $turns] = $this->conversation($messages, 'model');
        $request = [
            'contents' => array_map(static fn(array $message): array => [
                'role' => $message['role'],
                'parts' => [['text' => $message['content']]]
            ], $turns),
            'generationConfig' => ['maxOutputTokens' => self::OUTPUT_TOKENS]
        ];
        if ($system !== '') {
            $request['systemInstruction'] = ['parts' => [['text' => $system]]];
        }
        if ($config->output === 'function') {
            $request['tools'] = [['functionDeclarations' => [[
                'name' => self::REPLY_FUNCTION,
                'description' => self::REPLY_DESCRIPTION,
                'parametersJsonSchema' => $schema
            ]]]];
            $request['toolConfig'] = ['functionCallingConfig' => [
                'mode' => 'ANY',
                'allowedFunctionNames' => [self::REPLY_FUNCTION]
            ]];
        } else {
            $request['generationConfig']['responseMimeType'] = 'application/json';
            $request['generationConfig']['responseJsonSchema'] = $schema;
        }

        $response = $this->transport->post(
            'https://generativelanguage.googleapis.com/v1beta/models/' . $model . ':generateContent',
            ['x-goog-api-key' => $config->key],
            $request
        );
        $candidate = $response['candidates'][0] ?? [];
        $parts = $candidate['content']['parts'] ?? [];
        if (($candidate['finishReason'] ?? null) !== 'STOP' || !is_array($parts)) {
            throw new ProviderException(ProviderException::INVALID_RESPONSE);
        }
        $content = [];
        foreach ($parts as $part) {
            if (($part['thought'] ?? false) === true) {
                continue;
            }
            if ($config->output === 'function' && isset($part['functionCall'])) {
                if (($part['functionCall']['name'] ?? null) !== self::REPLY_FUNCTION) {
                    throw new ProviderException(ProviderException::INVALID_RESPONSE);
                }
                $content[] = $part['functionCall']['args'] ?? null;
            } elseif ($config->output === 'json_schema' && is_string($part['text'] ?? null)) {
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
