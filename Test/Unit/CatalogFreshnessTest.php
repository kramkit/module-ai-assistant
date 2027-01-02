<?php
declare(strict_types=1);

namespace KramKit\AiAssistant\Test\Unit;

use PHPUnit\Framework\TestCase;

class CatalogFreshnessTest extends TestCase
{
    public function testBundledAndModuleGuidesCoverCurrentModuleSources(): void
    {
        $moduleRoot = dirname(__DIR__, 2);
        $products = $this->readJson($moduleRoot . '/etc/products.json');
        $guides = $this->readJson($moduleRoot . '/etc/guides.json');
        $byModule = array_column($products, null, 'module');
        self::assertCount(count($products), $byModule, 'Bundled product module names must be unique.');

        $manifests = glob(dirname($moduleRoot) . '/KramKit_*/composer.json');
        $manifests = array_unique([$moduleRoot . '/composer.json', ...($manifests ?: [])]);
        foreach ($manifests as $path) {
            $manifest = $this->readJson($path);
            $source = dirname($path);
            $moduleConfig = simplexml_load_file($source . '/etc/module.xml');
            self::assertNotFalse($moduleConfig, $path);
            $module = (string) $moduleConfig->module['name'];
            $product = $byModule[$module] ?? null;
            $moduleGuides = array_filter($guides, static fn (array $guide): bool => $guide['module'] === $module);
            $localGuide = $source . '/etc/assistant-guide.json';
            if (is_file($localGuide)) {
                self::assertNull($product, "$module already has a bundled product.");
                self::assertSame([], $moduleGuides, "$module already has bundled guides.");
                $resource = $this->readJson($localGuide);
                $product = $resource['product'];
                $moduleGuides = $resource['guides'];
                self::assertNull($product['url'] ?? null, $module);
                self::assertNotEmpty($moduleGuides, $module);
                foreach ($moduleGuides as $guide) {
                    self::assertSame($module, $guide['module']);
                    self::assertNull($guide['url'] ?? null, $module);
                }
            } else {
                self::assertArrayHasKey($module, $byModule, 'Add the module to etc/products.json.');
            }
            self::assertSame($module, $product['module']);
            self::assertSame($manifest['name'], $product['package'], $module);

            $versionFile = $source . '/VERSION';
            $version = is_file($versionFile)
                ? trim((string) file_get_contents($versionFile))
                : ($manifest['version'] ?? null);
            if ($version === null) {
                continue; // A Composer-tagged checkout may not declare its release in the source files.
            }

            $current = array_filter($moduleGuides, static fn (array $guide): bool =>
                in_array($version, $guide['versions'], true));
            $body = implode("\n\n", array_column($current, 'body'));
            self::assertMatchesRegularExpression('/^Configuration\R\S/mu', $body, "$module $version needs setup.");
            self::assertMatchesRegularExpression('/^Verification\R\S/mu', $body, "$module $version needs verification.");
            $changelog = $source . '/CHANGELOG.md';
            $release = preg_quote($version, '/');
            $releaseHeading = '/^## [^\r\n]*?(?<![0-9.])' . $release . '(?![\w.-])/m';
            if (is_file($changelog) && preg_match($releaseHeading, (string) file_get_contents($changelog))) {
                self::assertMatchesRegularExpression('/^Changes\R\S/mu', $body, "$module $version needs release notes.");
            }
        }
    }

    private function readJson(string $path): array
    {
        return json_decode((string) file_get_contents($path), true, 8, JSON_THROW_ON_ERROR);
    }
}
