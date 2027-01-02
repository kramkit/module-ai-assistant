<?php
declare(strict_types=1);

namespace KramKit\AiAssistant\Model;

use InvalidArgumentException;
use JsonException;
use KramKit\AiAssistant\Api\CentralInterface;
use Magento\Framework\Module\Dir\Reader;

class Knowledge
{
    private array $bundled = [];
    private array $moduleGuides = [];

    public function __construct(
        private readonly CentralInterface $central,
        private readonly Reader $reader,
        private readonly SafeText $safe
    ) {
    }

    private function bundled(string $file): array
    {
        return $this->bundled[$file] ??= json_decode(
            file_get_contents($this->reader->getModuleDir('etc', 'KramKit_AiAssistant') . '/' . $file . '.json'),
            true,
            8,
            JSON_THROW_ON_ERROR
        );
    }

    public function productLabels(array $modules): array
    {
        $labels = array_column($this->localProducts($modules), 'name', 'module');
        $result = [];
        foreach ($modules as $module) {
            $result[$module] = $labels[$module] ?? $module;
        }
        asort($result, SORT_NATURAL | SORT_FLAG_CASE);
        return $result;
    }

    private function localProducts(array $modules): array
    {
        $products = array_column($this->bundled('products'), null, 'module');
        foreach ($modules as $module) {
            if (!is_string($module) || isset($products[$module])
                || preg_match('/^KramKit_[A-Za-z0-9]+$/D', $module) !== 1
            ) {
                continue;
            }

            $resource = $this->moduleGuides[$module] ??= $this->readModuleGuides($module);
            if ($resource) {
                $products[$module] = $resource['product'];
            }
        }
        return $products;
    }

    private function readModuleGuides(string $module): array
    {
        try {
            $directory = $this->reader->getModuleDir('', $module);
        } catch (InvalidArgumentException) {
            return [];
        }
        if (!is_string($directory) || $directory === '') {
            return [];
        }

        $resource = $this->readOptionalJson($directory . '/etc/assistant-guide.json');
        $product = $resource['product'] ?? null;
        $guides = $resource['guides'] ?? null;
        if (array_diff_key($resource, ['product' => true, 'guides' => true])
            || !is_array($product) || ($product['module'] ?? null) !== $module
            || array_diff(array_keys($product), ['module', 'name', 'summary', 'package', 'url', 'guidance_only', 'aliases'])
            || ($product['url'] ?? null) !== null
            || ($product['guidance_only'] ?? true) !== true
            || !$this->guideText($product['name'] ?? null, 256)
            || !$this->guideText($product['summary'] ?? null, 4096)
            || !is_string($product['package'] ?? null)
            || preg_match('~^kramkit/module-[a-z0-9-]{1,100}$~D', $product['package']) !== 1
            || !is_array($guides) || !array_is_list($guides) || !$guides
        ) {
            return [];
        }
        if (array_key_exists('aliases', $product)) {
            if (!is_array($product['aliases']) || !array_is_list($product['aliases'])) {
                return [];
            }
            foreach ($product['aliases'] as $alias) {
                if (!$this->guideText($alias, 256)) {
                    return [];
                }
            }
        }
        $manifest = $this->readOptionalJson($directory . '/composer.json');
        if (($manifest['name'] ?? null) !== $product['package']) {
            return [];
        }
        foreach ($guides as $guide) {
            if (!is_array($guide) || ($guide['module'] ?? null) !== $module
                || array_diff(array_keys($guide), ['module', 'versions', 'title', 'body', 'url'])
                || ($guide['url'] ?? null) !== null
                || !$this->guideText($guide['title'] ?? null, 256)
                || !$this->guideText($guide['body'] ?? null, 24576)
                || !$this->exactVersions($guide['versions'] ?? null)
            ) {
                return [];
            }
        }
        return compact('product', 'guides');
    }

    private function readOptionalJson(string $path): array
    {
        if (!is_file($path) || !is_readable($path)) {
            return [];
        }
        $contents = file_get_contents($path, false, null, 0, 65537);
        if (!is_string($contents) || strlen($contents) > 65536) {
            return [];
        }
        try {
            $data = json_decode($contents, true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return [];
        }
        return is_array($data) ? $data : [];
    }

    private function exactVersions(mixed $versions): bool
    {
        if (!is_array($versions) || !array_is_list($versions) || !$versions) {
            return false;
        }
        foreach ($versions as $version) {
            if (!is_string($version) || strlen($version) > 64
                || preg_match('/^\d+\.\d+\.\d+(?:[-+][0-9A-Za-z.+-]+)?$/D', $version) !== 1
            ) {
                return false;
            }
        }
        return true;
    }

    private function guideText(mixed $value, int $maximum): bool
    {
        return is_string($value) && trim($value) !== '' && strlen($value) <= $maximum
            && preg_match('~\x00|https?://|www\.|\]\(|<[A-Za-z/][^>]*>~iu', $value) === 0;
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
        $local = $this->localProducts(array_keys($installed));
        $products = $local;
        if ($catalog['version'] !== null) {
            // Keep installed products missing from an older snapshot, without advertising unpublished ones.
            $products = array_intersect_key($local, $installed);
            foreach ($catalog['products'] as $entry) {
                $id = $entry['module'];
                $fallback = $local[$id] ?? [];
                $entry['aliases'] = array_unique(array_filter([
                    ...($entry['aliases'] ?? []), ...($fallback['aliases'] ?? []), $fallback['name'] ?? null,
                ]));
                $products[$id] = $entry + $fallback;
            }
        }
        $named = $this->namedProduct($query, $products, $module);
        $module = $named ?? $module;
        $documents = [];
        if (isset($installed[$module])) {
            $matchesVersion = static fn (array $doc): bool => $doc['module'] === $module
                && in_array($installed[$module], $doc['versions'], true);
            $documents = array_filter($catalog['documents'], $matchesVersion);
            if (isset($local[$module])) {
                $additional = $this->supplement($documents, $matchesVersion, $this->moduleGuides[$module]['guides'] ?? null);
                if (!$documents && $additional) {
                    $products[$module] = $local[$module];
                }
                $documents = array_merge($documents, $additional);
            }
        }
        $reference = [];
        foreach ($documents as $doc) {
            $score = 0;
            $excerpt = '';
            $title = $this->words($doc['title']);
            $titleScore = count(array_intersect($terms, $title));
            $hasSections = false;
            foreach ($this->passages($doc['body']) as $chunk) {
                $matches = count(array_intersect($terms, array_merge($title, $this->words($chunk))));
                $hasPath = str_contains($chunk, 'Stores → Configuration');
                $setup = $hasPath || str_starts_with($chunk, "Configuration\n")
                    || in_array('configuration', $title, true);
                // A translated question may share only the product name with the English guide.
                $section = match (true) {
                    str_starts_with($chunk, "Changes\n") => 'Changes',
                    str_starts_with($chunk, "Verification\n") => 'Verification',
                    $setup => 'Configuration',
                    default => null,
                };
                if ($section !== null) {
                    $hasSections = true;
                    if (in_array(strtolower($section), $terms, true)) {
                        $matches += 3;
                    }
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
            // A name match alone would select the overview and crowd out release-specific sections.
            if ($score > ($hasSections ? $titleScore : 0)) {
                $items[] = $this->item('guide', $doc['title'], $excerpt, $doc['url'] ?? null, 1 + $score);
            }
        }
        // A keyword hit and the product summary may already occupy two of the four slots.
        // Keep release notes and setup ahead of a generic verification reminder.
        foreach (['Configuration', 'Changes', 'Verification'] as $heading) {
            if (!isset($reference[$heading])) {
                continue;
            }
            $section = $reference[$heading];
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

    /** A snapshot may contain only a short setup note for an add-on. Fill gaps for the same release. */
    private function supplement(array $documents, callable $matchesVersion, ?array $localGuides): array
    {
        $published = implode("\n", array_column($documents, 'body'));
        $missing = [];
        foreach (['Configuration', 'Verification', 'Changes'] as $section) {
            if (!preg_match('/^' . $section . '\R/mu', $published)
                && !($section === 'Configuration' && str_contains($published, 'Stores → Configuration'))
            ) {
                $missing[] = $section;
            }
        }
        if (!$missing) {
            return [];
        }
        $guides = array_filter($localGuides ?? $this->bundled('guides'), $matchesVersion);
        if (!$documents) {
            return $guides;
        }
        $extra = [];
        foreach ($guides as $guide) {
            $parts = [];
            foreach (preg_split('/\R{2,}/u', $guide['body']) as $part) {
                // Legacy guides consist of a single unlabelled setup paragraph.
                $section = preg_match('/^(Configuration|Verification|Changes)\R/u', $part, $header)
                    ? $header[1] : 'Configuration';
                if (in_array($section, $missing, true)) {
                    $parts[] = $part;
                }
            }
            if ($parts) {
                $guide['body'] = implode("\n\n", $parts);
                $extra[] = $guide;
            }
        }
        return $extra;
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
                if (($name === $module || $name === $package) && str_contains($query, $name)) {
                    $matches[$module] = max($matches[$module] ?? 0, 1000 + mb_strlen($label));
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
        $text = preg_replace('/\b(?:changed|changelog|updates?|release notes|what[’\x27]s new)\b/iu', 'changes', $text);
        $text = preg_replace('/\b(?:verify|test|testing)\b/iu', 'verification', $text);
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
