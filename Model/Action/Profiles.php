<?php
declare(strict_types=1);

namespace KramKit\AiAssistant\Model\Action;

use Magento\Framework\Component\ComponentRegistrar;
use Magento\Framework\Component\ComponentRegistrarInterface;
use Magento\Framework\Exception\LocalizedException;

/** Only local files shipped by enabled products can describe configuration. */
class Profiles
{
    private const LIMIT = 32768;
    private const KEYS = [
        'path', 'title', 'reason', 'scopes', 'value', 'small_value', 'large_value', 'storage_path', 'backend_model',
    ];
    private array $profiles = [];

    public function __construct(private readonly ComponentRegistrarInterface $registrar)
    {
    }

    public function definition(string $module): ?array
    {
        $profile = $this->read($module);
        if (!$profile) {
            return null;
        }
        $definition = $profile;
        $definition['profile'] = hash('sha256', json_encode($profile, JSON_THROW_ON_ERROR));
        foreach ($profile['fields'] as $alias => $rule) {
            $definition['fields'][$alias] = [
                'path' => $rule['path'],
                'storage_path' => $rule['storage_path'] ?? $rule['path'],
                'backend_model' => $rule['backend_model'] ?? '',
                'scopes' => $rule['scopes'],
                'schema' => ['type' => 'boolean', 'title' => $rule['title'], 'description' => $rule['reason']],
            ];
        }
        return $definition;
    }

    public function needsCatalogSize(array $capabilities): bool
    {
        $profile = $this->read($capabilities['module']);
        foreach ($capabilities['current'] as $alias => $current) {
            $rule = $profile['fields'][$alias] ?? [];
            if ($current['writable'] && (isset($rule['small_value']) || isset($rule['large_value']))) {
                return true;
            }
        }
        return false;
    }

    public function suggest(array $capabilities, array $store): array
    {
        $profile = $this->read($capabilities['module']);
        if (!$profile) {
            throw new LocalizedException(__('This product has no local configuration advice.'));
        }
        $size = match ($store['catalog_products'] ?? '') {
            '1-100' => 'small_value',
            '101-10000', '10001+' => 'large_value',
            default => null,
        };
        $changes = [];
        $reasons = [];
        $missingSize = false;
        foreach ($capabilities['current'] as $alias => $current) {
            $rule = $profile['fields'][$alias] ?? null;
            if (!$rule || !$current['writable']) {
                continue;
            }
            // With no catalog evidence, leave size-dependent settings alone.
            if ($size === null && (isset($rule['small_value']) || isset($rule['large_value']))) {
                $missingSize = true;
                continue;
            }
            $value = $size === null ? $rule['value'] : ($rule[$size] ?? $rule['value']);
            if ($current['value'] !== $value) {
                $changes[$alias] = $value;
                $reasons[] = (string)__($rule['reason']);
            }
        }
        if ($missingSize) {
            $reasons[] = (string)__('Catalog size is unavailable. Settings that depend on it were left unchanged.');
        }
        return ['answer' => implode("\n", array_unique($reasons)), 'changes' => $changes];
    }

    private function read(string $module): ?array
    {
        if (array_key_exists($module, $this->profiles)) {
            return $this->profiles[$module];
        }
        $directory = $this->registrar->getPath(ComponentRegistrar::MODULE, $module);
        if (!$directory || !is_file($directory . '/etc/assistant.json')) {
            return $this->profiles[$module] = null;
        }
        $path = $directory . '/etc/assistant.json';
        $raw = is_readable($path) ? file_get_contents($path, false, null, 0, self::LIMIT + 1) : false;
        $profile = is_string($raw) && strlen($raw) <= self::LIMIT ? json_decode($raw, true, 8) : null;
        if (!is_array($profile) || !is_array($profile['fields'] ?? null) || !$profile['fields']
            || !is_string($profile['acl'] ?? null)
            || array_diff(array_keys($profile), ['acl', 'cache_types', 'fields'])
            || !$this->strings($profile['cache_types'] ?? [])
        ) {
            throw new \UnexpectedValueException('Invalid local configuration profile.');
        }
        foreach ($profile['fields'] as $rule) {
            if (!is_array($rule) || in_array(null, $rule, true) || array_diff(array_keys($rule), self::KEYS)
                || !$this->strings($rule['scopes'] ?? null)
                || !is_bool($rule['value'] ?? null)
                || !is_string($rule['path'] ?? null)
                || !is_string($rule['storage_path'] ?? '')
                || !is_string($rule['backend_model'] ?? '')
                || !is_string($rule['title'] ?? null) || trim($rule['title']) === '' || strlen($rule['title']) > 120
                || !is_string($rule['reason'] ?? null) || trim($rule['reason']) === '' || strlen($rule['reason']) > 500
                || !is_bool($rule['large_value'] ?? false) || !is_bool($rule['small_value'] ?? false)
            ) {
                throw new \UnexpectedValueException('Invalid local configuration recommendation.');
            }
        }
        return $this->profiles[$module] = $profile;
    }

    private function strings(mixed $items): bool
    {
        return is_array($items) && array_is_list($items) && array_filter($items, 'is_string') === $items;
    }
}
