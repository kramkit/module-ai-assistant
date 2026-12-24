<?php
declare(strict_types=1);

namespace KramKit\AiAssistant\Api;

/**
 * Future opt-in recommendations, separate from requested replies and service notices.
 *
 * @api
 */
interface RecommendationInterface
{
    /** Recheck installation preferences and claim the current session slot atomically before display. */
    public function claim(string $sessionId): ?array;

    /** Record the installation-specific seen, deferred or dismissed decision. */
    public function acknowledge(string $id, string $decision, ?int $deferUntil): void;
}
