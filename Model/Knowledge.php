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
        return $this->lookup($query, $module, $installed)['items'];
    }

    /** Resolve an explicitly named product without changing the Admin page or its permissions. */
    public function lookup(string $query, string $module, array $installed): array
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
        $named = $this->namedProduct($query, $products, $module);
        $module = $named ?? $module;
        $configuration = in_array('configuration', $terms, true);
        $matchesVersion = static fn (array $doc): bool => $doc['module'] === $module
            && isset($installed[$module]) && in_array($installed[$module], $doc['versions'], true);
        $documents = array_filter($catalog['documents'], $matchesVersion);
        // Earlier snapshots omit add-on guides and do not label the setup section.
        if ($catalog['version'] !== null && isset($installed[$module])
            && in_array($module, array_column($products, 'module'), true)
            && !preg_match('/^Configuration\R|Stores → Configuration/mu', implode("\n", array_column($documents, 'body')))
        ) {
            $dir = $this->reader->getModuleDir('etc', 'KramKit_AiAssistant');
            $guides = json_decode(file_get_contents($dir . '/guides.json'), true, 8, JSON_THROW_ON_ERROR);
            $documents = array_merge(array_filter($guides, $matchesVersion), $documents);
        }
        $reference = [];
        foreach ($documents as $doc) {
            $score = 0;
            $excerpt = '';
            $title = $this->words($doc['title']);
            foreach ($this->passages($doc['body']) as $chunk) {
                $matches = count(array_intersect($terms, array_merge($title, $this->words($chunk))));
                $hasPath = str_contains($chunk, 'Stores → Configuration');
                $setup = $hasPath || str_starts_with($chunk, "Configuration\n")
                    || in_array('configuration', $title, true);
                if ($configuration && $setup) {
                    $matches += 2;
                }
                // A translated question may share only the product name with the English guide.
                if ($setup || str_starts_with($chunk, "Verification\n")) {
                    $section = $setup ? 'Configuration' : 'Verification';
                    // The menu path may follow a paragraph about an optional feature.
                    if (!isset($reference[$section]) || $hasPath) {
                        $reference[$section] = $this->item(
                            'guide', $doc['title'] . ' — ' . $section, $chunk, $doc['url'] ?? null, 1
                        );
                    }
                }
                if ($matches > $score) {
                    $score = $matches;
                    $excerpt = $chunk;
                }
            }
            if ($score > 0) {
                $items[] = $this->item('guide', $doc['title'], $excerpt, $doc['url'] ?? null, 1 + $score);
            }
        }
        foreach ($reference as $section) {
            if (!in_array($section['text'], array_column($items, 'text'), true)) {
                $items[] = $section;
            }
        }
        foreach (['product' => $products, 'service' => $catalog['services']] as $kind => $entries) {
            foreach ($entries as $entry) {
                $name = $entry['name'];
                $summary = $entry['summary'];
                $owner = $entry['module'] ?? null;
                if ($owner && $owner !== $module && ($named || array_key_exists($owner, $installed))) {
                    continue;
                }
                $words = $this->words($name . ' ' . $summary . ' ' . implode(' ', $entry['features'] ?? []));
                $score = count(array_intersect($terms, $words));
                if ($owner === $module) {
                    $kindName = array_key_exists($owner, $installed) ? 'current' : 'product';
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
        $top = array_slice($items, 0, 4);
        if ($named && !array_intersect(['product', 'current'], array_column($top, 'kind'))) {
            foreach ($items as $item) {
                if (in_array($item['kind'], ['product', 'current'], true)) {
                    $top[3] = $item;
                    break;
                }
            }
        }
        return ['module' => $module, 'items' => $top];
    }

    private function namedProduct(string $query, array $products, string $current): ?string
    {
        $normalize = static fn (string $text): string =>
            trim(preg_replace('/[^\p{L}\p{N}]+/u', ' ', mb_strtolower($text)));
        $text = ' ' . $normalize($query) . ' ';
        $generic = in_array($current, ['', 'KramKit_Core', 'KramKit_AiAssistant'], true);
        $matches = [];
        foreach ($products as $entry) {
            $module = $entry['module'];
            $package = $entry['package'] ?? '';
            $slug = preg_replace('~^kramkit/module-~', '', $package);
            $names = [$module, $entry['name'], $package, ...($entry['aliases'] ?? [])];
            if ($generic || $current === $module || str_contains($slug, '-')) {
                $names[] = $slug;
            }
            foreach ($names as $name) {
                $label = $normalize($name);
                if ($label === '' || !str_contains($text, ' ' . $label . ' ')) {
                    continue;
                }
                // The words "at checkout" or "in the order grid" often refer to a field of this product.
                if (!$generic && $module !== $current && !str_contains($query, $name)
                    && !preg_match('/\b(?:configure|set up|settings for) ' . preg_quote($label, '/') . ' /u', $text)
                ) {
                    continue;
                }
                if ($label === 'pay' && !str_contains($query, 'PAY.')) {
                    continue;
                }
                $matches[$module] = max($matches[$module] ?? 0, mb_strlen($label));
            }
        }
        if (!$matches) {
            return null;
        }
        $specific = array_keys($matches, max($matches), true);
        return count($specific) === 1 ? $specific[0] : null;
    }

    private function passages(string $body): \Generator
    {
        foreach (preg_split('/\R{2,}/u', strip_tags($body)) as $paragraph) {
            if (!preg_match('/^(?:php )?bin\/magento |^composer /i', trim($paragraph))) {
                yield from mb_str_split(trim($paragraph), 500);
            }
        }
    }

    private function words(string $text): array
    {
        $text = preg_replace('/\b(?:configure|configuration|settings|setup|set up)\b/iu', 'configuration', $text);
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
