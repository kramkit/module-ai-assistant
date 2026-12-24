<?php
declare(strict_types=1);

namespace KramKit\AiAssistant\Api\Provider;

use KramKit\AiAssistant\Model\Provider\PersonalConfig;

interface AdapterInterface
{
    /** @param list<array{role: string, content: string}> $messages */
    public function complete(PersonalConfig $config, array $messages, array $schema): string;
}
