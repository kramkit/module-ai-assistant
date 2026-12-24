<?php
declare(strict_types=1);

namespace KramKit\AiAssistant\Model\Provider;

use KramKit\AiAssistant\Api\Provider\AdapterInterface;
use KramKit\AiAssistant\Api\Provider\TransportInterface;

abstract class AbstractAdapter implements AdapterInterface
{
    protected const REPLY_FUNCTION = 'kramkit_reply';
    protected const REPLY_DESCRIPTION = 'Return the assistant answer and proposed configuration changes.';
    protected const OUTPUT_TOKENS = 4096;

    public function __construct(protected readonly TransportInterface $transport)
    {
    }

    protected function conversation(array $messages, string $assistantRole): array
    {
        $system = [];
        $turns = [];
        foreach ($messages as $message) {
            if ($message['role'] === 'system') {
                $system[] = $message['content'];
            } else {
                $turns[] = [
                    'role' => $message['role'] === 'assistant' ? $assistantRole : 'user',
                    'content' => $message['content']
                ];
            }
        }
        return [implode("\n\n", $system), $turns];
    }

    protected function arguments(mixed $content): string
    {
        if (is_array($content)) {
            $content = json_encode($content, JSON_UNESCAPED_UNICODE);
        }
        return $this->text($content);
    }

    protected function text(mixed $content): string
    {
        if (!is_string($content) || $content === '' || strlen($content) > 65536) {
            throw new ProviderException(ProviderException::INVALID_RESPONSE);
        }
        return $content;
    }
}
