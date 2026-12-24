<?php
declare(strict_types=1);

namespace KramKit\AiAssistant\Api;

/**
 * Future feature intake. No implementation or network binding is enabled in this release.
 *
 * @api
 */
interface DemandInterface
{
    /** Submit a reviewed need under separate, verified installation consent. */
    public function submit(string $requestId, string $need, array $relatedModules, string $consentId): string;

    /** Return only verified releases for this authenticated requester. */
    public function availableFeatures(): array;
}
