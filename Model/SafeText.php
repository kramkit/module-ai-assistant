<?php
declare(strict_types=1);

namespace KramKit\AiAssistant\Model;

use Magento\Framework\Exception\LocalizedException;

class SafeText
{
    public function input(mixed $value, int $max = 1800): string
    {
        if (!is_string($value) || trim($value) === '' || !mb_check_encoding($value, 'UTF-8')
            || mb_strlen($value) > $max || str_contains($value, "\0")
        ) {
            throw new LocalizedException(__('Enter a message of up to %1 characters.', $max));
        }
        if (preg_match('/(?:\b(?:\d{1,3}\.){3}\d{1,3}\b|(?:\b[\da-f]{1,4}:){3,}|<[^>]+>)/iu', $value)
            || preg_match('/-----BEGIN |(?:authorization|cookie|bearer|password|secret|api[ _-]?key|token|passwd|session[ _-]?id|customer[ _-]?id)\s*[=: ]\s*\S+/iu', $value)
            || preg_match('~(?:https?://|www\.|\S+@\S+\.\S+|[A-Za-z0-9_+/=-]{28,}|(?:\d[\s().+-]*){8,})~iu', $value)
            || preg_match('/(?:sk-|ghp_|AIza|xox[baprs]-|eyJ)[a-zA-Z0-9_-]{5,}/', $value)
        ) {
            throw new LocalizedException(__('Remove personal details, credentials, long identifiers and URLs before sending.'));
        }
        return trim($value);
    }

    public function link(mixed $value): ?string
    {
        if (!is_string($value) || !preg_match('~^https://(?:docs\.)?kramkit\.com/[a-z0-9/_#.-]*$~iD', $value)) {
            return null;
        }
        return $value;
    }
}
