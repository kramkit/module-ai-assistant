<?php
declare(strict_types=1);

namespace KramKit\AiAssistant\Model\Action;

use JsonSchema\Validator;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Module\Manager;

class ProviderRegistry
{
    private const SCOPES = ['default', 'websites', 'stores'];
    private const TYPES = ['boolean', 'integer', 'number', 'string'];
    private const KEYWORDS = ['type', 'title', 'description', 'enum', 'minimum', 'maximum', 'minLength', 'maxLength'];
    private const CACHE_TYPES = ['block_html', 'full_page'];

    /**
     * @param array<string,object> $providers
     */
    public function __construct(
        private readonly Manager $modules,
        private readonly FieldPolicy $policy,
        private readonly Profiles $profiles,
        private readonly array $providers = [],
    ) {
    }

    public function get(string $module, string $scope): array
    {
        $provider = $this->providers[$module] ?? null;
        if (!preg_match('/^KramKit_[A-Za-z0-9_]+$/D', $module)
            || in_array($module, ['KramKit_Core', 'KramKit_AiAssistant'], true)
            || !$this->modules->isEnabled($module)
        ) {
            throw new LocalizedException(__('This module does not provide Assistant configuration.'));
        }

        if (!in_array($scope, self::SCOPES, true)) {
            throw new LocalizedException(__('Select a valid configuration scope.'));
        }

        $definition = $provider ? $provider->getDefinition() : $this->profiles->definition($module);
        if (!$definition) {
            throw new LocalizedException(__('This module does not provide Assistant configuration.'));
        }
        $acl = $definition['acl'] ?? '';
        $fields = $definition['fields'] ?? [];
        $cacheTypes = $definition['cache_types'] ?? [];
        if (!is_string($acl)
            || (!$this->sharedCheckout($module, $acl)
                && !preg_match('/^' . preg_quote($module, '/') . '::[a-zA-Z0-9_]+$/D', $acl))
            || !is_array($fields)
            || $fields === []
            || count($fields) > 32
            || !is_array($cacheTypes)
            || array_diff($cacheTypes, self::CACHE_TYPES)
        ) {
            throw new \UnexpectedValueException('Invalid Assistant configuration provider definition.');
        }

        $registeredFields = [];
        $paths = [];
        foreach ($fields as $alias => $field) {
            $path = $field['path'] ?? '';
            $storage = $field['storage_path'] ?? $path;
            $backend = $field['backend_model'] ?? '';
            $scopes = $field['scopes'] ?? [];
            $schema = $field['schema'] ?? [];
            if (!is_string($alias)
                || !preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $alias)
                || !is_string($path)
                || !preg_match('#^[a-z0-9_]+/[a-z0-9_]+/[a-z0-9_]+$#D', $path)
                || !is_string($storage) || !is_string($backend) || isset($paths[$storage])
                || !$this->ownsPath($module, $acl, $path)
                || !is_array($scopes)
                || $scopes === []
                || array_diff($scopes, self::SCOPES)
                || !is_array($schema)
                || !in_array($schema['type'] ?? null, self::TYPES, true)
                || array_diff(array_keys($schema), self::KEYWORDS)
                || !$this->policy->permits($acl, $path, $scopes, $storage, $backend, $schema['type'] === 'boolean')
            ) {
                throw new \UnexpectedValueException('Invalid Assistant configuration field definition.');
            }
            $paths[$storage] = true;
            if (in_array($scope, $scopes, true)) {
                $registeredFields[$alias] = ['path' => $storage, 'schema' => $schema];
            }
        }

        if ($registeredFields === []) {
            throw new LocalizedException(__('This module has no Assistant configuration at the selected scope.'));
        }

        ksort($registeredFields);
        $result = ['acl' => $acl, 'fields' => $registeredFields, 'cache_types' => array_values($cacheTypes)];
        if (!$provider) {
            $result['profile'] = $definition['profile'];
        }
        return $result;
    }

    private function sharedCheckout(string $module, string $acl): bool
    {
        return $acl === 'KramKit_Checkout::config'
            && str_starts_with($module, 'KramKit_Checkout')
            && $this->modules->isEnabled('KramKit_Checkout');
    }

    private function ownsPath(string $module, string $acl, string $path): bool
    {
        if (!$this->sharedCheckout($module, $acl)) {
            return true;
        }
        if ($module === 'KramKit_Checkout') {
            return in_array($path, [
                'kramkit_checkout/customization/show_coupon',
                'kramkit_checkout/customization/show_comment',
            ], true);
        }
        if ($module === 'KramKit_CheckoutInsights') {
            return $path === 'kramkit_checkout/insights/show_report_methodology';
        }
        $suffix = substr($module, strlen('KramKit_Checkout'));
        $id = $suffix === 'AdobePayments' ? 'adobe_payments' : strtolower($suffix);
        return method_exists(\KramKit\Checkout\Model\Config::class, 'paymentGuidance')
            && preg_match('/^[A-Za-z0-9]+$/D', $suffix) === 1
            && $path === 'kramkit_checkout/payment_guidance/' . $id;
    }

    public function schema(array $fields): array
    {
        return [
            'type' => 'object',
            'minProperties' => 1,
            'additionalProperties' => false,
            'properties' => (object) array_map(static fn (array $field): array => $field['schema'], $fields),
        ];
    }

    public function validate(
        string $module,
        string $scope,
        int $scopeId,
        array $schema,
        array $current,
        array $changes,
    ): void {
        foreach ($changes as $alias => $value) {
            $type = $schema['properties']->{$alias}['type'] ?? null;
            if (!is_string($alias)
                || !array_key_exists($alias, $current)
                || !$this->isExpectedType($value, $type)
                || (is_string($value) && (strlen($value) > 255 || preg_match('//u', $value) !== 1))
                || (is_float($value) && !is_finite($value))
            ) {
                throw new LocalizedException(__('The proposed changes contain an unsupported field or value.'));
            }
        }

        $document = (object) $changes;
        $schemaDocument = json_decode(json_encode($schema, JSON_THROW_ON_ERROR), false, 512, JSON_THROW_ON_ERROR);
        $validator = new Validator();
        $validator->validate($document, $schemaDocument);
        if (!$validator->isValid()) {
            throw new LocalizedException(__('The proposed changes do not match the configuration schema.'));
        }

        $this->validateDependencies($module, $scope, $scopeId, $current, $changes);
    }

    public function validateDependencies(
        string $module,
        string $scope,
        int $scopeId,
        array $current,
        array $changes,
    ): void {
        $definition = $this->get($module, $scope);
        foreach ($changes as $alias => $value) {
            $this->policy->validate($definition['fields'][$alias]['path'], $value, $scope, $scopeId);
        }
        $provider = $this->providers[$module] ?? null;
        if ($provider && is_callable([$provider, 'validate'])) {
            $provider->validate($current, array_replace($current, $changes), $scope, $scopeId);
        }
    }

    private function isExpectedType(mixed $value, ?string $type): bool
    {
        return match ($type) {
            'boolean' => is_bool($value),
            'integer' => is_int($value),
            'number' => is_int($value) || is_float($value),
            'string' => is_string($value),
            default => false,
        };
    }
}
