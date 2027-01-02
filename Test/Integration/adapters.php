<?php
declare(strict_types=1);

use KramKit\AiAssistant\Model\Action\Engine;
use KramKit\AiAssistant\Model\Action\FieldPolicy;
use KramKit\AiAssistant\Model\Action\Profiles;
use KramKit\AiAssistant\Model\Action\ProviderRegistry;
use Magento\Config\Model\Config\Structure;
use Magento\Framework\Component\ComponentRegistrarInterface;
use Magento\Framework\Config\FileResolverInterface;
use Magento\Framework\Module\Manager;
use Magento\Framework\Module\ModuleListInterface;

if (PHP_SAPI !== 'cli' || getenv('KRAMKIT_ASSISTANT_TEST') !== 'disposable' || !isset($verified['KramKit_Checkout'])) {
    throw new RuntimeException('Run products.php with --adapter-fixtures from a complete source checkout.');
}

// The provider packages stay uninstalled. Merge their real Admin XML only into a private structure.
$roots = [];
$xml = [];
foreach ($configurable as $entry) {
    $module = $entry['module'];
    if (!str_starts_with($module, 'KramKit_Checkout') || $module === 'KramKit_CheckoutInsights') {
        continue;
    }
    $roots[$module] = dirname(__DIR__, 3) . '/' . $module;
    $path = $roots[$module] . '/etc/adminhtml/system.xml';
    $assert(is_file($path), 'Missing adapter source ' . $module);
    $xml[$path] = file_get_contents($path);
}
$source = new class ($roots, $xml) implements ComponentRegistrarInterface, ModuleListInterface, FileResolverInterface {
    public function __construct(private array $roots, private array $xml)
    {
    }
    public function get($filename, $scope)
    {
        return $this->xml;
    }
    public function getPaths($type)
    {
        return $this->roots;
    }
    public function getPath($type, $componentName)
    {
        return $this->roots[$componentName] ?? null;
    }
    public function getAll()
    {
        return $this->roots;
    }
    public function getOne($name)
    {
        return $this->roots[$name] ?? null;
    }
    public function getNames()
    {
        return array_keys($this->roots);
    }
    public function has($name)
    {
        return isset($this->roots[$name]);
    }
};
$structure = clone $om->get(Structure\Data::class);
$structure->get();
$reader = $om->create(Structure\Reader::class, ['fileResolver' => $source]);
$structure->merge($reader->read('adminhtml'));
$policy = $om->create(FieldPolicy::class, [
    'structure' => $om->create(Structure::class, ['structureData' => $structure]),
]);
$profiles = new Profiles($source);
$fixtureRegistry = new ProviderRegistry(
    $om->create(Manager::class, ['moduleList' => $source]),
    $policy,
    $profiles
);
$fixture = $om->create(Engine::class, ['registry' => $fixtureRegistry]);
$storeId = (int)$store->getId();
$checked = 0;
foreach (array_diff(array_keys($roots), array_keys($verified)) as $module) {
    $denied(fn () => $engine->capabilities($module, 'stores', $storeId));
    $caps = $fixture->capabilities($module, 'stores', $storeId);
    $advice = $profiles->suggest($caps, []);
    $assert($advice['changes'] === ['show_payment_guidance' => true], 'Expected disabled guidance for ' . $module);
    $field = $fixtureRegistry->get($module, 'stores')['fields']['show_payment_guidance'];
    $assert(str_starts_with($field['path'], 'kramkit_checkout/payment_guidance/'), 'Unexpected adapter path.');
    $plan = $fixture->preview($module, 'stores', $storeId, $advice['changes']);
    $applied = false;
    try {
        $assert(!$config->isSetFlag($field['path'], 'stores', $storeId), 'Preview wrote guidance.');
        $result = $fixture->apply($plan['id']);
        $applied = true;
        $assert(!$result['refresh_pending'] && $config->isSetFlag($field['path'], 'stores', $storeId),
            'Guidance was not saved for ' . $module);
        $restored = $fixture->rollback($plan['id']);
        $applied = false;
        $assert(!$restored['refresh_pending'] && !$config->isSetFlag($field['path'], 'stores', $storeId)
            && $caps['current'] === $fixture->capabilities($module, 'stores', $storeId)['current'], 'Failed to restore ' . $module);
        ++$checked;
    } finally {
        if ($applied) {
            $fixture->rollback($plan['id']);
        }
        $db->delete($audit, ['action_id = ?' => $plan['id']]);
    }
}
printf("%d additional payment adapter configuration fixtures passed. No payment requests were made.\n", $checked);
