<?php
declare(strict_types=1);

namespace KramKit\AiAssistant\Model;

/** Interprets only the statuses visible to the current administrator. */
class HealthGuidance
{
    public function build(array $report, int $now): array
    {
        $items = [];
        $latest = $report['last_success_utc'] ?? null;
        $time = is_string($latest) && $latest !== '' ? strtotime($latest . ' UTC') : false;
        if ($time === false || $time > $now || $now - $time > 86400) {
            $items[] = [
                'priority' => (string)__('High'),
                'evidence' => $time === false || $time > $now
                    ? (string)__('No reliable successful cron time is available.')
                    : (string)__('No successful cron job has been recorded in the last 24 hours.'),
                'next' => (string)__('Check the cron schedule and recent failures with your hosting administrator. A successful job alone does not prove that every cron task is healthy.'),
            ];
        }
        foreach ($report['indexes'] as $id => $status) {
            if ($status === 'invalid') {
                $items[] = [
                    'priority' => (string)__('High'),
                    'evidence' => (string)__('Index %1 requires an update.', $id),
                    'next' => (string)__('Check the indexer schedule and cron, then verify that this index becomes valid.'),
                ];
            } elseif ($status === 'working') {
                $items[] = [
                    'priority' => (string)__('Review'),
                    'evidence' => (string)__('Index %1 is processing.', $id),
                    'next' => (string)__('Check its status again after the current work finishes; investigate if it remains processing.'),
                ];
            }
        }
        foreach ($report['caches'] as $id => $status) {
            if ($status === 'invalidated') {
                $items[] = [
                    'priority' => (string)__('Review'),
                    'evidence' => (string)__('Cache %1 is invalidated.', $id),
                    'next' => in_array('cache/' . $id, $report['actions'], true)
                        ? (string)__('Review the cache clean action below if appropriate, then check the status again.')
                        : (string)__('Ask an authorized administrator to review the cache status.'),
                ];
            }
        }
        return $items;
    }
}
