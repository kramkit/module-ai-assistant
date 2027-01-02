<?php
declare(strict_types=1);

use KramKit\AiAssistant\Api\CentralInterface;
use KramKit\AiAssistant\Model\Action\Engine;
use KramKit\AiAssistant\Model\Action\ProviderRegistry;
use KramKit\AiAssistant\Model\PageContext;
use KramKit\AiAssistant\Model\Proposal;
use KramKit\AiAssistant\Model\Workspace;
use Magento\Backend\Model\Auth\Session;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\State;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\ObjectManager\ConfigLoaderInterface;
use Magento\Framework\View\LayoutInterface;
use Magento\Store\Model\StoreManagerInterface;
use Magento\User\Model\User;

if (PHP_SAPI !== 'cli' || getenv('KRAMKIT_ASSISTANT_TEST') !== 'disposable'
    || !is_file('app/bootstrap.php') || empty($argv[1]) || empty($argv[2])
) {
    throw new RuntimeException('Run only in a disposable Magento root with an administrator ID and store view ID.');
}
require 'app/bootstrap.php';
$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$state = $om->get(State::class);
if ($state->getMode() !== State::MODE_DEVELOPER) {
    throw new RuntimeException('Use developer mode for this test.');
}
$state->setAreaCode('adminhtml');
$om->configure($om->get(ConfigLoaderInterface::class)->load('adminhtml'));
$assert = static function (bool $pass, string $message): void {
    if (!$pass) {
        throw new RuntimeException($message);
    }
};
$denied = static function (callable $action): void {
    try {
        $action();
    } catch (LocalizedException) {
        return;
    }
    throw new RuntimeException('Unexpected permission.');
};
$user = $om->create(User::class)->load((int)$argv[1]);
$om->get(Session::class)->setUser($user)->refreshAcl($user);
$store = $om->get(StoreManagerInterface::class)->getStore((int)$argv[2]);
$central = $om->get(CentralInterface::class);
$assert(!$central->connected() && $store->getId() > 0, 'Use a disconnected test store.');
$installed = $central->inventory();
$catalog = json_decode(file_get_contents(dirname(__DIR__, 2) . '/etc/products.json'), true, 8, JSON_THROW_ON_ERROR);
$configurable = array_filter($catalog, static fn (array $entry): bool => empty($entry['guidance_only']));
$products = array_intersect(array_column($configurable, 'module'), array_keys($installed));
$assert(count($products) >= 2, 'Install at least two test products.');
$engine = $om->get(Engine::class);
$registry = $om->get(ProviderRegistry::class);
$workspace = $om->get(Workspace::class);
$pages = $om->get(PageContext::class);
$request = $om->get(RequestInterface::class);
$request->setRouteName('adminhtml')->setControllerName('system_config')->setActionName('edit');
$request->setParam('section', 'kramkit_assistant');
$layout = $om->get(LayoutInterface::class);
$config = $om->get(ScopeConfigInterface::class);
$resource = $om->get(ResourceConnection::class);
$db = $resource->getConnection();
$audit = $resource->getTableName('kramkit_assistant_config_action');
$scopes = ['stores' => (int)$store->getId(), 'websites' => (int)$store->getWebsiteId(), 'default' => 0];
$verified = [];
$tested = [];
$fields = 0;
$suggestions = 0;
foreach ($scopes as $scope => $scopeId) {
    $request->setParam('store', $scope === 'stores' ? $scopeId : null);
    $request->setParam('website', $scope === 'websites' ? $scopeId : null);
    $capture = static fn () => $pages->capture($layout)['token'];
    $origin = $capture();
    $index = $workspace->run($origin, 'open', []);
    $assert(!$index['fields'] && !$index['suggest'], 'Assistant must not configure itself.');
    $denied(fn () => $workspace->run($origin, 'select', ['module' => 'Magento_Config']));
    $denied(fn () => $workspace->run($origin, 'select', ['module' => 'KramKit_Core']));
    $denied(fn () => $workspace->run($origin, 'select', ['module' => 'KramKit_AiAssistant']));
    foreach ($products as $module) {
        if (!isset($index['products'][$module])) {
            $denied(fn () => $workspace->run($origin, 'select', ['module' => $module]));
            continue;
        }
        $origin = $capture();
        $selected = $workspace->run($origin, 'select', [
            'module' => $module, 'scope' => 'stores', 'scope_id' => 999999,
        ]);
        $token = $selected['token'];
        $page = $pages->resolve($token);
        $assert($token !== $origin && $page['module'] === $module && $selected['suggest']
            && $page['scope'] === $scope && $page['scope_id'] === $scopeId, 'Invalid target ' . $module);
        $assert($pages->resolve($origin)['module'] === 'KramKit_AiAssistant', 'Another tab changed.');
        $definition = $registry->get($module, $scope);
        $before = $selected['fields'];
        $changes = [];
        $read = static fn (string $alias): bool =>
            $config->isSetFlag($definition['fields'][$alias]['path'], $scope, $scopeId);
        foreach ($before as $alias => $field) {
            $assert($field['writable'] && $field['value'] === $read($alias), 'Unexpected value ' . $module . '/' . $alias);
            $changes[$alias] = !$field['value'];
        }
        $schema = $om->get(Proposal::class)->schema($engine->capabilities($module, $scope, $scopeId));
        $assert($schema['properties']['changes']['items']['properties']['field']['enum'] === array_keys($changes),
            'Unexpected AI aliases.');
        $verified[$module][] = $scope;
        // Exercise each field once, preferring a store override to a global change.
        if (!array_diff_key($changes, $tested[$module] ?? [])) {
            continue;
        }
        $ids = [];
        $applied = null;
        try {
            $advice = $workspace->run($token, 'suggest', []);
            if (isset($advice['plan'])) {
                $ids[] = $advice['plan']['id'];
                $assert($advice['plan']['status'] === 'pending', 'Local advice bypassed review.');
                $suggestions++;
            }
            $assert($advice['answer'] !== '', 'Empty recommendation.');
            $preview = $workspace->run($token, 'preview', ['changes' => $changes])['plan'];
            $ids[] = $preview['id'];
            $assert($workspace->run($token, 'open', [])['fields'] === $before, 'Preview wrote config.');
            $denied(fn () => $workspace->run($origin, 'apply', ['id' => $preview['id']]));
            $result = $workspace->run($token, 'apply', ['id' => $preview['id']])['plan'];
            $applied = $preview['id'];
            $assert($result['status'] === 'applied' && !$result['refresh_pending'], 'Refresh failed for ' . $module);
            foreach ($changes as $alias => $value) {
                $assert($value === $read($alias), 'Magento did not apply ' . $module . '/' . $alias);
            }
            $undo = $workspace->run($token, 'rollback', ['id' => $applied])['plan'];
            $applied = null;
            $assert($undo['status'] === 'rolled_back' && !$undo['refresh_pending'], 'Rollback refresh failed.');
            $assert($workspace->run($token, 'open', [])['fields'] === $before, 'Inheritance changed.');
            foreach ($before as $alias => $field) {
                $assert($field['value'] === $read($alias), 'Magento did not restore ' . $module . '/' . $alias);
            }
            $tested[$module] = $changes;
            $fields += count($changes);
        } finally {
            if ($applied) {
                $engine->rollback($applied);
            }
            if ($ids) {
                $db->delete($audit, ['action_id IN (?)' => $ids]);
                $assert(!$db->fetchOne($db->select()->from($audit, 'action_id')->where('action_id IN (?)', $ids)),
                    'Fixture cleanup failed.');
            }
        }
    }
}
$assert(!array_diff($products, array_keys($verified)), 'Missing products: ' . implode(', ', array_diff($products, array_keys($verified))));
echo json_encode($verified, JSON_THROW_ON_ERROR) . "\n";
printf("%d products, %d distinct fields, %d field round trips, %d nonempty suggestions.\n",
    count($verified), array_sum(array_map('count', $tested)), $fields, $suggestions);

if (($argv[3] ?? '') === '--adapter-fixtures') {
    require __DIR__ . '/adapters.php';
}
