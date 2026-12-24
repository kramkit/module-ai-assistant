<?php
declare(strict_types=1);

namespace KramKit\AiAssistant\Api;

/**
 * Optional access to the KramKit platform. Local features must tolerate an offline implementation.
 */
interface CentralInterface
{
    public function connected(): bool;

    /** @return array{status: string, data: array} */
    public function request(string $operation, array $payload = []): array;

    /** @return array<string, mixed> */
    public function catalog(): array;

    /** @return array{status: string, version: ?int} */
    public function sync(): array;

    /** @return array<string, ?string> Enabled KramKit module names and verified package versions. */
    public function inventory(): array;
}
