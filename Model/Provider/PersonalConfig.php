<?php
declare(strict_types=1);

namespace KramKit\AiAssistant\Model\Provider;

class PersonalConfig
{
    public function __construct(
        public readonly string $adapter,
        public readonly string $model,
        #[\SensitiveParameter] public readonly string $key,
        public readonly string $endpoint,
        public readonly string $accountId,
        public readonly string $output
    ) {
    }
}
