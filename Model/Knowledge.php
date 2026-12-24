<?php
declare(strict_types=1);

namespace KramKit\AiAssistant\Model;

use KramKit\AiAssistant\Api\CentralInterface;
use Magento\Framework\Module\Dir\Reader;

class Knowledge
{
    public function __construct(
        private readonly CentralInterface $central,
        private readonly Reader $reader,
        private readonly SafeText $safe
    ) {
    }

    public function productLabels(array $modules): array
    {
        $dir = $this->reader->getModuleDir('etc', 'KramKit_AiAssistant');
        $catalog = json_decode(file_get_contents($dir . '/products.json'), true, 8, JSON_THROW_ON_ERROR);
        $labels = array_column($catalog, 'name', 'module');
        $result = [];
        foreach ($modules as $module) {
            $result[$module] = $labels[$module] ?? $module;
        }
        asort($result, SORT_NATURAL | SORT_FLAG_CASE);
        return $result;
    }

    public function search(string $query, string $module, array $installed): array
    {
        $catalog = $this->central->catalog();
        $items = [];
        $terms = $this->words($query);
        $products = $catalog['products'];
        if ($catalog['version'] === null) {
            $dir = $this->reader->getModuleDir('etc', 'KramKit_AiAssistant');
            $products = json_decode(file_get_contents($dir . '/products.json'), true, 8, JSON_THROW_ON_ERROR);
            $catalog['documents'] = json_decode(file_get_contents($dir . '/guides.json'), true, 8, JSON_THROW_ON_ERROR);
        }
        foreach ($catalog['documents'] as $doc) {
            if ($doc['module'] !== $module || !isset($installed[$module])
                || !in_array($installed[$module], $doc['versions'], true)
            ) {
                continue;
            }
            $score = 0;
            $excerpt = '';
            $title = $this->words($doc['title']);
            foreach (mb_str_split(strip_tags($doc['body']), 500) as $chunk) {
                $matches = count(array_intersect($terms, array_merge($title, $this->words($chunk))));
                if ($matches > $score) {
                    $score = $matches;
                    $excerpt = $chunk;
                }
            }
            if ($score > 0) {
                $items[] = $this->item('guide', $doc['title'], $excerpt, $doc['url'] ?? null, 1 + $score);
            }
        }
        foreach (['product' => $products, 'service' => $catalog['services']] as $kind => $entries) {
            foreach ($entries as $entry) {
                $name = $entry['name'];
                $summary = $entry['summary'];
                $owner = $entry['module'] ?? null;
                if ($owner && $owner !== $module && array_key_exists($owner, $installed)) {
                    continue;
                }
                $words = $this->words($name . ' ' . $summary . ' ' . implode(' ', $entry['features'] ?? []));
                $score = count(array_intersect($terms, $words));
                if ($owner === $module) {
                    $kindName = 'current';
                    $score++;
                } elseif ($score > 0) {
                    $kindName = $kind;
                } else {
                    continue;
                }
                $items[] = $this->item($kindName, $name, $summary, $entry['url'] ?? null, $score);
            }
        }
        usort($items, static fn ($a, $b) => $b['score'] <=> $a['score']);
        return array_slice($items, 0, 4);
    }

    private function words(string $text): array
    {
        preg_match_all('/[\p{L}\p{N}]{3,}/u', mb_strtolower($text), $matches);
        return array_values(array_diff(array_unique($matches[0]), [
            'and', 'the', 'for', 'this', 'with', 'that', 'from', 'what', 'how', 'can', 'you', 'use',
            'magento', 'kramkit', 'store', 'module', 'support', 'please',
        ]));
    }

    private function item(string $kind, string $name, string $summary, ?string $url, int $score): array
    {
        return [
            'kind' => $kind,
            'title' => mb_substr($name, 0, 120),
            'text' => mb_substr(trim(strip_tags($summary)), 0, 550),
            'url' => $this->safe->link($url),
            'score' => $score,
        ];
    }
}
