<?php
declare(strict_types=1);

namespace KramKit\AiAssistant\Api\Action;

/**
 * Defines the scoped, non-sensitive configuration fields an installed module exposes to the Assistant.
 *
 * @api
 */
interface ConfigurationProviderInterface
{
    /**
     * @return array{acl:string,fields:array<string,array{path:string,schema:array,scopes:list<string>}>,cache_types?:list<string>}
     */
    public function getDefinition(): array;
}
