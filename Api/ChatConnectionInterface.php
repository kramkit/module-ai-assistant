<?php
declare(strict_types=1);

namespace KramKit\AiAssistant\Api;

interface ChatConnectionInterface extends CentralInterface
{
    /** Returns the current local enrollment identity for conversation history. */
    public function chatScope(): ?string;

    /** Sends only while the requested conversation identity still matches the active enrollment. */
    public function requestChat(array $payload, string $conversationScope): array;
}
