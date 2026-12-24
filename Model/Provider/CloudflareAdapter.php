<?php
declare(strict_types=1);

namespace KramKit\AiAssistant\Model\Provider;

class CloudflareAdapter extends AbstractAdapter
{
    public function complete(PersonalConfig $config, array $messages, array $schema): string
    {
        if ($config->output !== 'json_schema' || !preg_match('/\A[a-f0-9]{32}\z/i', $config->accountId)
            || !preg_match('~\A@[a-z0-9_.-]+(?:/[a-z0-9_.-]+){2,}\z~i', $config->model)
            || array_intersect(['.', '..'], explode('/', $config->model))
        ) {
            throw new ProviderException(ProviderException::SETTINGS);
        }

        $response = $this->transport->post(
            'https://api.cloudflare.com/client/v4/accounts/' . $config->accountId . '/ai/run/' . $config->model,
            ['Authorization' => 'Bearer ' . $config->key],
            [
                'messages' => $messages,
                'max_tokens' => self::OUTPUT_TOKENS,
                'stream' => false,
                'response_format' => ['type' => 'json_schema', 'json_schema' => $schema]
            ]
        );
        if (($response['success'] ?? false) !== true) {
            throw new ProviderException(ProviderException::INVALID_RESPONSE);
        }
        return $this->arguments($response['result']['response'] ?? null);
    }
}
