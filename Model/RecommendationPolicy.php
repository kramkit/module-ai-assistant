<?php
declare(strict_types=1);

namespace KramKit\AiAssistant\Model;

/** Local ceilings for a future campaign service. This policy never delivers a message. */
class RecommendationPolicy
{
    public function eligible(array $candidate, array $history, array $installed, int $now): bool
    {
        $type = $candidate['type'] ?? null;
        $days = ['product' => 14, 'service' => 30];
        if (!is_string($type) || !isset($days[$type]) || empty($candidate['id']) || ($history['opt_in'] ?? false) !== true
            || !empty($history['session_shown']) || ($history['month_count'] ?? 2) >= 2
            || ($history['deferred_until'] ?? 0) > $now
            || in_array($candidate['id'], $history['dismissed'] ?? [], true)
            || !is_int($candidate['local_score'] ?? null) || $candidate['local_score'] < 90
            || ($type === 'product' && (empty($candidate['module']) || array_key_exists($candidate['module'], $installed)))
        ) {
            return false;
        }
        $interval = max($days[$type], (int)($candidate['minimum_days'] ?? 0));
        $limit = min(2, (int)($candidate['monthly_limit'] ?? 2));
        return $history['month_count'] < $limit
            && $now - ($history['last_' . $type] ?? 0) >= $interval * 86400;
    }
}
