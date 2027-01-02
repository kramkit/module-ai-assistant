<?php
declare(strict_types=1);

namespace KramKit\AiAssistant\Model;

use KramKit\AiAssistant\Api\CentralInterface;
use Magento\Framework\Exception\LocalizedException;

class SafeText
{
    private ?array $publicIdentifiers = null;

    public function input(mixed $value, int $max = 1800, ?CentralInterface $central = null): string
    {
        if (!is_string($value) || trim($value) === '' || !mb_check_encoding($value, 'UTF-8')
            || mb_strlen($value) > $max || str_contains($value, "\0")
        ) {
            throw new LocalizedException(__('Enter a message of up to %1 characters.', $max));
        }
        if (preg_match('/(?:\b(?:\d{1,3}\.){3}\d{1,3}\b|(?:\b[\da-f]{1,4}:){3,}|<[^>]+>)/iu', $value)
            || preg_match('/-----BEGIN |(?:authorization|cookie(?! consent\b(?!\s*[:=]))|bearer|password|secret|api[ _-]?key|token|passwd|session[ _-]?id|customer[ _-]?id)\s*[=: ]\s*\S+/iu', $value)
            || preg_match('~(?:https?://|www\.|\S+@\S+\.\S+|(?:\d[\s().+-]*){8,})~iu', $value)
            || preg_match('/(?:sk-|ghp_|AIza|xox[baprs]-|eyJ)[a-zA-Z0-9_-]{5,}/', $value)
            || $this->hasUnknownIdentifier($value, $central)
        ) {
            throw new LocalizedException(__('Remove personal details, credentials, long identifiers and URLs before sending.'));
        }
        return trim($value);
    }

    private function hasUnknownIdentifier(string $value, ?CentralInterface $central): bool
    {
        if (!preg_match_all('~[A-Za-z0-9_+/=-]{28,}~', $value, $tokens)) {
            return false;
        }
        // Only complete identifiers from the bundled or synchronized public catalog may pass.
        if ($this->publicIdentifiers === null) {
            $products = json_decode(
                file_get_contents(dirname(__DIR__) . '/etc/products.json'),
                true,
                8,
                JSON_THROW_ON_ERROR
            );
            $this->publicIdentifiers = array_fill_keys(
                [...array_column($products, 'module'), ...array_column($products, 'package')],
                true
            );
        }
        $unknown = array_diff_key(array_flip($tokens[0]), $this->publicIdentifiers);
        if (!$unknown || !$central) {
            return (bool)$unknown;
        }
        foreach (array_keys($unknown) as $token) {
            if (!preg_match('~^(?:KramKit_[A-Za-z0-9]+|kramkit/module-[a-z0-9-]+)$~D', $token)) {
                return true;
            }
        }
        // Core serves a previously validated snapshot locally. Never fetch or sync on input.
        foreach ($central->catalog()['products'] as $product) {
            unset($unknown[$product['module']], $unknown[$product['package'] ?? '']);
        }
        return (bool)$unknown;
    }

    public function link(mixed $value): ?string
    {
        if (!is_string($value) || !preg_match('~^https://(?:docs\.)?kramkit\.com/[a-z0-9/_#.-]*$~iD', $value)) {
            return null;
        }
        return $value;
    }
}
