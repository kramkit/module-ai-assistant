<?php
declare(strict_types=1);

namespace KramKit\AiAssistant\Model;

use KramKit\AiAssistant\Api\CentralInterface;
use KramKit\AiAssistant\Model\Action\Engine;
use KramKit\AiAssistant\Model\Action\Profiles;
use Magento\Framework\Exception\LocalizedException;

class Workspace
{
    public function __construct(
        private readonly Access $access,
        private readonly PageContext $pages,
        private readonly Conversation $conversation,
        private readonly Knowledge $knowledge,
        private readonly CentralInterface $central,
        private readonly Engine $engine,
        private readonly Diagnostics $diagnostics,
        private readonly Support $support,
        private readonly StoreProfile $profile,
        private readonly SafeText $safe,
        private readonly Profiles $profiles,
        private readonly LocalRecommendations $recommendations,
        private readonly array $advisors = []
    ) {
    }

    public function run(string $token, string $action, array $data, ?string $adminLocale = null): array
    {
        $page = $this->pages->resolve($token);
        $this->access->requirePermission(match ($action) {
            'open', 'search', 'recommend' => 'use',
            'ask' => 'chat',
            'select', 'suggest', 'preview', 'apply', 'rollback', 'history' => 'apply',
            'report' => 'diagnostics',
            'maintenance', 'execute' => 'maintain',
            'draft', 'read', 'send', 'list', 'unread' => 'support',
            'sync' => 'sync',
            default => throw new LocalizedException(__('Unsupported Assistant request.')),
        });
        $id = is_string($data['id'] ?? null) ? $data['id'] : '';
        $question = is_string($data['question'] ?? null) ? $data['question'] : '';
        $scope = [$page['module'], $page['scope'], $page['scope_id']];
        return match ($action) {
            'open' => $this->open($page),
            'recommend' => ['offer' => $this->recommendations->offer($page['module'], $this->central->inventory())],
            'select' => $this->select($page, $data['module'] ?? null),
            'search' => $this->knowledge->lookup(
                $this->safe->input($question, central: $this->central),
                $page['module'],
                $this->central->inventory()
            ),
            'ask' => $this->conversation->ask($page, $token, $question, $adminLocale),
            'suggest' => $this->suggest($page),
            'preview' => ['plan' => $this->engine->preview(
                $page['module'], $page['scope'], $page['scope_id'],
                is_array($data['changes'] ?? null) ? $data['changes'] : []
            )],
            'history' => ['plans' => $this->engine->history(...$scope)],
            'apply', 'rollback' => $this->confirm($scope, $id, $action),
            'sync' => $this->central->sync(),
            'report' => $this->diagnostics->report(),
            'maintenance' => $this->diagnostics->preview($id),
            'execute' => $this->diagnostics->execute($id),
            'draft' => $this->support->preview($page, $data),
            'read', 'list', 'unread', 'send' => $this->support->run($action, $id),
        };
    }

    private function select(array $page, mixed $module): array
    {
        if (!is_string($module) || !array_key_exists($module, $this->central->inventory())) {
            throw new LocalizedException(__('Select an installed product.'));
        }
        // Only the product can change. The Admin page determines scope, owner and expiration.
        $this->engine->capabilities($module, $page['scope'], $page['scope_id']);
        $selected = $this->pages->selectProduct($page, $module);
        return ['token' => $selected['token']] + $this->open($selected);
    }

    private function open(array $page): array
    {
        $caps = $this->conversation->capabilities($page);
        $installed = $this->central->inventory();
        $products = [];
        if ($this->access->allowed('apply')) {
            try {
                $products = $this->engine->available(array_keys($installed), $page['scope']);
            } catch (LocalizedException) {
                // Magento configuration access can be narrower than Assistant access.
            }
        }
        return [
            'module' => $page['module'],
            'products' => $this->knowledge->productLabels($products),
            'support_products' => $this->access->allowed('support')
                ? $this->knowledge->productLabels(array_keys($installed)) : [],
            'version' => $installed[$page['module']] ?? null,
            'fields' => $caps['current'] ?? [],
            'schema' => $caps['schema']['properties'] ?? [],
            'suggest' => $caps && ($caps['local'] || isset($this->advisors[$page['module']])),
            'connected' => $this->central->connected(),
            'recommendations' => $this->access->flag('recommendations'),
        ];
    }

    private function suggest(array $page): array
    {
        $advisor = $this->advisors[$page['module']] ?? null;
        $caps = $this->conversation->capabilities($page);
        if (!$caps || (!$advisor && !$caps['local'])) {
            throw new LocalizedException(__('Local configuration advice is unavailable for this page.'));
        }
        $store = $advisor || $this->profiles->needsCatalogSize($caps) ? $this->profile->build($page, true) : [];
        $advice = ($advisor ?? $this->profiles)->suggest($caps, $store);
        if (!$advice['changes']) {
            return ['answer' => trim($advice['answer'] . "\n"
                . (string)__('No writable setting needs to change for this recommendation.'))];
        }
        return [
            'answer' => $advice['answer'],
            'plan' => $this->engine->preview(
                $page['module'], $page['scope'], $page['scope_id'], $advice['changes'], $caps
            ),
        ];
    }

    private function confirm(array $scope, string $id, string $action): array
    {
        foreach ($this->engine->history(...$scope) as $plan) {
            if ($plan['id'] === $id) {
                return ['plan' => $action === 'apply' ? $this->engine->apply($id) : $this->engine->rollback($id)];
            }
        }
        throw new LocalizedException(__('Select a recent plan for this module and scope.'));
    }
}
