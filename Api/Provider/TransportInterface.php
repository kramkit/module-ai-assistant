<?php
declare(strict_types=1);

namespace KramKit\AiAssistant\Api\Provider;

interface TransportInterface
{
    /** @param array<string, string> $headers */
    public function post(string $endpoint, array $headers, array $payload): array;
}
