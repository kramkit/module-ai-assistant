<?php
declare(strict_types=1);

namespace KramKit\AiAssistant\Model\Provider;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Encryption\EncryptorInterface;

class Settings
{
    private const PREFIX = 'kramkit_assistant/provider/';

    public function __construct(
        private readonly ScopeConfigInterface $config,
        private readonly EncryptorInterface $encryptor
    ) {
    }

    public function enabled(): bool
    {
        return $this->config->isSetFlag('kramkit_assistant/general/enabled')
            && $this->config->isSetFlag('kramkit_assistant/general/ai');
    }

    public function mode(): string
    {
        $value = $this->config->getValue(self::PREFIX . 'mode');
        $mode = $value === null || $value === '' ? 'shared' : $value;
        if (!in_array($mode, ['personal', 'shared'], true)) {
            throw new ProviderException(ProviderException::SETTINGS);
        }
        $savedKey = $this->config->getValue(self::PREFIX . 'api_key');
        if ($mode === 'shared' && $savedKey !== null && $savedKey !== '') {
            throw new ProviderException(ProviderException::MODE_CONFLICT);
        }
        return $mode;
    }

    /** Prevent an existing conversation from following a change of provider or credentials. */
    public function conversationScope(): string
    {
        return hash('sha256', json_encode([
            $this->mode(), $this->setting('adapter'), $this->setting('endpoint'),
            $this->setting('api_key'), $this->setting('account_id'), $this->setting('model'),
        ], JSON_THROW_ON_ERROR));
    }

    public function personal(): PersonalConfig
    {
        $adapter = $this->setting('adapter');
        $model = $this->setting('model');
        $output = $this->setting('structured_output') ?: 'json_schema';
        if (!preg_match('~\A[a-z0-9_]{1,32}\z~', $adapter)
            || !preg_match('~\A[a-zA-Z0-9_@./:+-]{1,200}\z~', $model)
            || !in_array($output, ['json_schema', 'function'], true)
        ) {
            throw new ProviderException(ProviderException::SETTINGS);
        }

        return new PersonalConfig(
            $adapter,
            $model,
            $this->key(),
            $this->setting('endpoint'),
            $this->setting('account_id'),
            $output
        );
    }

    private function setting(string $name): string
    {
        $value = $this->config->getValue(self::PREFIX . $name);
        return is_string($value) ? trim($value) : '';
    }

    private function key(): string
    {
        $encrypted = $this->setting('api_key');
        if (!preg_match('/\A\d+:\d+:[A-Za-z0-9+\/=]{1,4096}\z/', $encrypted)) {
            throw new ProviderException(ProviderException::KEY);
        }

        try {
            $key = $this->encryptor->decrypt($encrypted);
        } catch (\Exception) {
            throw new ProviderException(ProviderException::KEY);
        }
        if (!is_string($key) || !preg_match('/\A[\x21-\x7e]{1,1024}\z/', $key)) {
            throw new ProviderException(ProviderException::KEY);
        }
        return $key;
    }
}
