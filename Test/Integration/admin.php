<?php
declare(strict_types=1);

use KramKit\AiAssistant\Api\CentralInterface;
use KramKit\AiAssistant\Api\Provider\TransportInterface;
use KramKit\AiAssistant\Block\Adminhtml\Widget;
use KramKit\AiAssistant\Controller\Adminhtml\Assistant\Run;
use KramKit\AiAssistant\Model\Access;
use KramKit\AiAssistant\Model\Action\Engine;
use KramKit\AiAssistant\Model\Action\FieldPolicy;
use KramKit\AiAssistant\Model\Support;
use KramKit\AiAssistant\Model\OfflineCentral;
use KramKit\AiAssistant\Model\Conversation;
use KramKit\AiAssistant\Model\PageContext;
use KramKit\AiAssistant\Model\Provider\OpenAiAdapter;
use KramKit\AiAssistant\Model\Provider\Router;
use KramKit\AiAssistant\Model\Provider\Settings;
use KramKit\AiAssistant\Model\Workspace;
use KramKit\FreeGift\Model\Config;
use Magento\Backend\Model\Auth\Session;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\Config\MutableScopeConfigInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\App\Response\Http as Response;
use Magento\Framework\Data\Form\FormKey;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\State;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\ObjectManager\ConfigLoaderInterface;
use Magento\Framework\View\DesignInterface;
use Magento\Framework\View\LayoutInterface;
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
$assert = static function (bool $ok, string $message): void {
    if (!$ok) {
        throw new RuntimeException($message);
    }
};
$denied = static function (callable $run): void {
    try {
        $run();
    } catch (LocalizedException) {
        return;
    }
    throw new RuntimeException('The operation should have been denied.');
};
$store = (int)$argv[2];
$session = $om->get(Session::class);
$user = $om->create(User::class)->load((int)$argv[1]);
$assert((bool)$user->getId() && $store > 0, 'Missing fixture administrator or store.');
$session->setUser($user)->refreshAcl($user);
$om->get(DesignInterface::class)->setDesignTheme('Magento/backend', 'adminhtml');
$req = $om->get(RequestInterface::class);
$req->setRouteName('adminhtml')->setControllerName('system_config')->setActionName('edit');
$req->setParam('section', 'kramkit_freegift');
$req->setParam('store', (string)$store);
$layout = $om->get(LayoutInterface::class);
$widget = $layout->createBlock(Widget::class, 'kramkit.assistant.widget')
    ->setTemplate('KramKit_AiAssistant::widget.phtml');
$assert(str_contains($widget->toHtml(), 'class="kk-launch"'), 'Missing Admin launcher.');
$page = $om->get(PageContext::class)->capture($layout);
$assert($page['module'] === 'KramKit_FreeGift' && $page['scope'] === 'stores'
    && $page['scope_id'] === $store, 'Incorrect page or scope.');
$token = $page['token'];
$workspace = $om->get(Workspace::class);
$engine = $om->get(Engine::class);
$gift = $om->get(Config::class);
$central = $om->get(CentralInterface::class);
$assert(!$central->connected(), 'Disconnect this fixture before the offline test.');
$policy = $om->get(FieldPolicy::class);
$assert(!$policy->permits('KramKit_FreeGift::config', 'kramkit_assistant/provider/api_key', ['default']), 'Key access.');
$assert(!$policy->permits('KramKit_FreeGift::config', 'kramkit_health/general/dashboard', ['default']), 'Other module.');
$assert(!$policy->permits('KramKit_FreeGift::config', 'kramkit_freegift/commerce/denominations', ['stores']), 'Backend model.');
$open = $workspace->run($token, 'open', []);
$before = $open['fields'];
$assert(count($before) === 5 && $open['suggest'], 'Missing placement integration.');
foreach (['product', 'category'] as $field) {
    $assert($before[$field]['inherited'] && $before[$field]['writable'], 'Use inherited placement defaults.');
    $assert($gift->placement($store, $field) === $before[$field]['value'], 'Snapshot differs from Free Gift.');
}
$assert(count($workspace->run($token, 'report', [])['indexes']) > 0, 'Missing index statuses.');
$assert($workspace->run($token, 'search', ['question' => 'gift'])['items'] !== [], 'Missing catalog.');
$denied(fn () => $workspace->run('unissued', 'open', []));
$denied(fn () => $workspace->run($token, 'executeShell', []));
$denied(fn () => $workspace->run($token, 'maintenance', ['id' => 'cache/all']));
$denied(fn () => $workspace->run($token, 'preview', ['changes' => ['enabled' => false]]));
$denied(fn () => $workspace->run($token, 'preview', ['changes' => ['web/unsecure/base_url' => false]]));
$denied(fn () => $workspace->run($token, 'preview', ['changes' => ['product' => 'false']]));
$denied(fn () => $engine->preview('KramKit_FreeGift', 'websites', 0, ['product' => false]));
$controller = $om->get(Run::class);
$post = static function () use ($om, $controller): Response {
    $http = $om->create(Response::class);
    $controller->execute()->renderResult($http);
    return $http;
};
$assert($post()->getStatusCode() === 403, 'Unexpected non-POST response.');
$req->setMethod('POST')->setParam('form_key', 'invalid');
$req->setPostValue('payload', json_encode(['token' => $token, 'action' => 'open']));
$assert($post()->getStatusCode() === 403, 'Rejected form key expected.');
$req->setParam('form_key', $om->get(FormKey::class)->getFormKey());
$assert(json_decode($post()->getBody(), true)['data']['fields'] === $before, 'POST failed.');
$req->setParam('section', 'kramkit_assistant');
$req->setParam('store', null);
$form = $layout->createBlock(Magento\Config\Block\System\Config\Form::class, 'assistant.settings')->toHtml();
$assert(str_contains($form, 'kramkit_assistant_provider_api_key'), 'Missing provider settings.');
$req->setParam('section', 'kramkit_freegift');
$req->setParam('store', (string)$store);
$draft = $workspace->run($token, 'draft', [
    'type' => 'feature_request', 'subject' => 'Gift placements', 'body' => 'Can I customize the banner?',
]);
$assert(isset($draft['preview']['context']['module']) && !isset($draft['preview']['actor']), 'Unsafe support draft.');
$denied(fn () => $workspace->run($token, 'send', ['id' => 'forged']));
$denied(fn () => $workspace->run($token, 'list', []));
$localSupport = new class extends OfflineCentral {
    public array $calls = [];
    public function __construct()
    {
    }
    public function inventory(): array
    {
        return ['KramKit_FreeGift' => '2.2.0'];
    }
    public function request(string $operation, array $payload = []): array
    {
        $this->calls[] = [$operation, $payload];
        return ['status' => 'ok', 'data' => match ($operation) {
            'ticket.create', 'ticket.reply' => ['id' => 'case_123'],
            'notifications' => ['notifications' => [['unread' => true]]],
            'ticket.list' => ['tickets' => [['id' => 'case_123', 'subject' => 'Gift', 'unread' => true]]],
            'ticket.read' => ['id' => 'case_123', 'messages' => [['author' => 'Team', 'body' => 'Choose a store view.']],
                'url' => 'https://kramkit.com/tickets/case_123'],
        }];
    }
};
$support = $om->create(Support::class, ['central' => $localSupport]);
$case = $support->preview($page, ['type' => 'support', 'subject' => 'Gift', 'body' => 'Which scope?']);
$assert(!$localSupport->calls, 'A draft sent a message.');
$assert($support->run('send', $case['review'])['id'] === 'case_123', 'Missing ticket ID.');
$denied(fn () => $support->run('send', $case['review']));
$assert($support->run('unread', '')['unread'] === 1, 'Missing reply notice.');
$assert($support->run('list', '')['tickets'][0]['id'] === 'case_123', 'Missing ticket.');
$assert($support->run('read', 'case_123')['messages'][0]['author'] === 'Team', 'Missing message.');
$reply = $support->preview($page, ['id' => 'case_123', 'body' => 'Thank you.']);
$support->run('send', $reply['review']);
$assert($localSupport->calls[4][0] === 'ticket.reply', 'Missing ticket reply.');
$assert(count(array_unique(array_column(array_column($localSupport->calls, 1), 'actor'))) === 1, 'Actor changed.');
$config = $om->create(MutableScopeConfigInterface::class);
$config->setValue('kramkit_assistant/general/enabled', '0');
$disabled = $om->create(Access::class, ['config' => $config]);
$assert(!$disabled->allowed('use'), 'Disabling Assistant failed.');
$assert($om->create(PageContext::class, ['access' => $disabled])->capture($layout) === null, 'Disabled launcher.');
$assert($gift->placement($store, 'product') === $before['product']['value'], 'Free Gift needs Assistant.');
$config->setValue('kramkit_assistant/general/enabled', '1');
$config->setValue('kramkit_assistant/general/ai', '1');
$config->setValue('kramkit_assistant/provider/mode', 'personal');
$config->setValue('kramkit_assistant/provider/api_key', $om->get(EncryptorInterface::class)->encrypt('test-fixture'));
$config->setValue('kramkit_assistant/provider/adapter', 'openai');
$config->setValue('kramkit_assistant/provider/model', 'fixture');
$transport = new class implements TransportInterface {
    public array $changes;
    public bool $clarify = true;

    public function post(string $endpoint, array $headers, array $payload): array
    {
        if (!isset($payload['response_format']['json_schema']['schema']['properties']['changes'])
            || str_contains(json_encode($payload['messages']), 'test-fixture')
        ) {
            throw new RuntimeException('Invalid structured provider request.');
        }
        return ['choices' => [[
            'finish_reason' => 'stop',
            'message' => ['content' => json_encode([
                'decision' => $this->clarify ? 'clarify' : 'propose',
                'answer' => $this->clarify ? 'Which gift placements should change?' : 'Review the two placements.',
                'changes' => $this->changes,
            ], JSON_THROW_ON_ERROR)],
        ]]];
    }
};
foreach (['product', 'category'] as $field) {
    $transport->changes[] = ['field' => $field, 'value' => !$before[$field]['value']];
}
$router = $om->create(Router::class, [
    'settings' => $om->create(Settings::class, ['config' => $config]),
    'adapters' => ['openai' => new OpenAiAdapter($transport)],
]);
$fixtureAccess = $om->create(Access::class, ['config' => $config]);
$test = $om->create(Workspace::class, [
    'access' => $fixtureAccess,
    'conversation' => $om->create(Conversation::class, ['access' => $fixtureAccess, 'router' => $router]),
]);
$actionIds = [];
$applied = null;
try {
    $suggested = $workspace->run($token, 'suggest', []);
    if (isset($suggested['plan'])) {
        $actionIds[] = $suggested['plan']['id'];
        $assert($suggested['plan']['status'] === 'pending', 'Local advice must be reviewed.');
    }
    $history = $workspace->run($token, 'history', [])['plans'];
    $clarification = $test->run($token, 'ask', ['question' => 'Change the gift placements.']);
    if (isset($clarification['plan']['id'])) {
        $actionIds[] = $clarification['plan']['id'];
    }
    $assert($clarification['decision'] === 'clarify' && $clarification['plan'] === null, 'Unexpected plan.');
    $assert($workspace->run($token, 'history', [])['plans'] === $history, 'Clarification created a pending plan.');
    $transport->clarify = false;
    $proposal = $test->run($token, 'ask', ['question' => 'Toggle the product and category placements only.']);
    $plan = $proposal['plan'];
    $actionIds[] = $plan['id'];
    $assert($plan['status'] === 'pending' && count($plan['changes']) === 2, 'Missing structured preview.');
    $assert($workspace->run($token, 'open', [])['fields'] === $before, 'Preview changed state.');
    $other = $workspace->run($token, 'preview', ['changes' => ['category' => !$before['category']['value']]]);
    $actionIds[] = $other['plan']['id'];
    $result = $workspace->run($token, 'apply', ['id' => $plan['id']])['plan'];
    $applied = $plan['id'];
    $assert($result['status'] === 'applied' && !$result['refresh_pending'], 'Apply or refresh failed.');
    $denied(fn () => $workspace->run($token, 'apply', ['id' => $plan['id']]));
    $denied(fn () => $workspace->run($token, 'apply', ['id' => $other['plan']['id']]));
    foreach (['product', 'category'] as $field) {
        $assert($gift->placement($store, $field) !== $before[$field]['value'], 'Native setting did not change.');
    }
    $restored = $workspace->run($token, 'rollback', ['id' => $plan['id']])['plan'];
    $applied = null;
    $assert($restored['status'] === 'rolled_back' && !$restored['refresh_pending'], 'Rollback failed.');
    $assert($workspace->run($token, 'open', [])['fields'] === $before, 'Inheritance changed after rollback.');
    $denied(fn () => $workspace->run($token, 'rollback', ['id' => $plan['id']]));
    foreach (['product', 'category'] as $field) {
        $assert($gift->placement($store, $field) === $before[$field]['value'], 'Free Gift did not recover.');
    }
    $req->setRouteName('adminhtml')->setControllerName('system_account')->setActionName('index');
    $ordinaryLayout = $om->create(LayoutInterface::class);
    $assert($om->get(PageContext::class)->capture($ordinaryLayout) === null, 'Unexpected global widget.');
    $config->setValue('kramkit_assistant/general/all_pages', '1');
    $global = $om->create(Access::class, ['config' => $config]);
    $assert($om->create(PageContext::class, ['access' => $global])->capture($ordinaryLayout) !== null, 'All pages mode.');
    $session->setUser(null);
    $denied(fn () => $workspace->run($token, 'open', []));
    echo "Admin, offline, fixture AI, scoped apply, stale plan, replay and rollback checks passed.\n";
} finally {
    if ($applied !== null) {
        $engine->rollback($applied);
    }
    if ($actionIds) {
        $resource = $om->get(ResourceConnection::class);
        $resource->getConnection()->delete(
            $resource->getTableName('kramkit_assistant_config_action'),
            ['action_id IN (?)' => $actionIds]
        );
    }
}
