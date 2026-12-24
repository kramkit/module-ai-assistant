<?php
declare(strict_types=1);

namespace KramKit\AiAssistant\Model\Action;

use Magento\Config\Model\Config\BackendFactory;
use Magento\Config\Model\Config\Source\Yesno;
use Magento\Config\Model\Config\Structure;
use Magento\Framework\Exception\LocalizedException;

/** Check local declarations against the installed Magento configuration tree. */
class FieldPolicy
{
    private const VISIBILITY = [
        'default' => 'showInDefault',
        'websites' => 'showInWebsite',
        'stores' => 'showInStore',
    ];
    private const REMAPS = [
        'kramkit_checkout/customization/show_coupon' => 'kramkit_checkout/general/show_coupon',
        'kramkit_checkout/customization/show_comment' => 'kramkit_checkout/general/show_comment',
    ];
    // These particular yes/no fields use scalar validation and ordinary config row storage.
    private const VALIDATORS = [
        'kramkit_ga/server/display_delivery' => 'KramKit\GoogleAnalytics\Model\Config\Backend',
        'kramkit_seo/markup/og' => 'KramKit\SeoSuite\Model\Config\Backend',
        'kramkit_seo/markup/twitter' => 'KramKit\SeoSuite\Model\Config\Backend',
        'kramkit_speed/media/dimensions' => 'KramKit\PageSpeedOptimizer\Model\Config\Backend',
        'kramkit_speed/loading/decode' => 'KramKit\PageSpeedOptimizer\Model\Config\Backend',
        'kramkit_navigation/general/swatches' => 'KramKit\LayerNavigation\Model\Config\SettingsBackend',
        'kramkit_navigation/profiles/show_help' => 'KramKit\LayerNavigation\Model\Profile\Backend',
    ];

    public function __construct(private readonly Structure $structure, private readonly BackendFactory $backends)
    {
    }

    public function permits(
        string $acl,
        string $path,
        array $scopes,
        ?string $storage = null,
        string $backend = '',
        bool $boolean = false
    ): bool {
        if (!preg_match('#^kramkit_[a-z0-9_]+/[a-z0-9_]+/[a-z0-9_]+$#D', $path)) {
            return false;
        }
        [$section, $group] = explode('/', $path);
        $storage ??= $path;
        if (in_array($section, ['kramkit_assistant', 'kramkit_core'], true)
            || preg_match('/(?:password|secret|token|api_key|credential|private_key)/i', $path)
            || preg_match('#/(?:consent|security|payment|credentials|enabled|tracking|debug)(?:/|$)#', $path)
            || $storage !== (self::REMAPS[$path] ?? $path)
            || $backend !== (self::VALIDATORS[$path] ?? '')
            || (!$boolean && ($storage !== $path || $backend !== ''))
        ) {
            return false;
        }
        $parent = $this->structure->getElement($section)->getData();
        if (($parent['resource'] ?? '') !== $acl) {
            return false;
        }
        $container = $this->structure->getElement($section . '/' . $group)->getData();
        $field = $this->structure->getElement($path)->getData();
        if (($field['_elementType'] ?? '') !== 'field'
            || ($field['path'] ?? '') . '/' . ($field['id'] ?? '') !== $path
            || !in_array($field['type'] ?? '', ['select', 'text'], true)
            || ($boolean && ($field['type'] !== 'select' || ($field['source_model'] ?? '') !== Yesno::class))
            || ($field['backend_model'] ?? '') !== $backend
            || ($field['config_path'] ?? $path) !== $storage
        ) {
            return false;
        }
        foreach ($scopes as $scope) {
            $key = self::VISIBILITY[$scope] ?? '';
            if (empty($parent[$key]) || empty($container[$key]) || empty($field[$key])) {
                return false;
            }
        }
        return true;
    }

    public function validate(string $path, mixed $value, string $scope, int $scopeId): void
    {
        if (!isset(self::VALIDATORS[$path])) {
            return;
        }
        $model = $this->backends->create(self::VALIDATORS[$path]);
        $raw = $value ? '1' : '0';
        $model->setPath($path)->setScope($scope)->setScopeId($scopeId)->setValue($raw);
        $model->beforeSave();
        if (!is_bool($value) || $model->getValue() !== $raw) {
            throw new LocalizedException(__('A product validator rejected this setting.'));
        }
    }
}
