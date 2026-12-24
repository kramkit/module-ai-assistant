<?php
declare(strict_types=1);

namespace KramKit\AiAssistant\Api;

/** @api */
interface LocalAdviceInterface
{
    /** @return array{answer:string,changes:array<string,bool>} */
    public function suggest(array $capabilities, array $profile): array;
}
