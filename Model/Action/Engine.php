<?php
declare(strict_types=1);

namespace KramKit\AiAssistant\Model\Action;

use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Config\ReinitableConfigInterface;
use Magento\Framework\Event\ManagerInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\MessageQueue\PoisonPill\PoisonPillPutInterface;
use Psr\Log\LoggerInterface;

class Engine
{
    private const PREVIEW_LIFETIME = 900;

    public function __construct(
        private readonly Access $access,
        private readonly ProviderRegistry $registry,
        private readonly Storage $storage,
        private readonly ReinitableConfigInterface $appConfig,
        private readonly TypeListInterface $cacheTypes,
        private readonly PoisonPillPutInterface $consumerSignal,
        private readonly LoggerInterface $logger,
        private readonly ManagerInterface $events,
    ) {
    }

    /** List only accessible modules. No settings are read for unselected products. */
    public function available(array $modules, string $scope): array
    {
        $this->access->adminId();
        $available = [];
        foreach ($modules as $module) {
            try {
                $this->getDefinition($module, $scope);
                $available[] = $module;
            } catch (LocalizedException | \UnexpectedValueException) {
                // Incompatible releases, missing profiles and inaccessible sections are excluded.
                continue;
            }
        }
        return $available;
    }

    public function capabilities(string $module, string $scope, int $scopeId): array
    {
        $this->access->adminId();
        $definition = $this->getDefinition($module, $scope);
        $chain = $this->storage->scopeChain($scope, $scopeId);
        $snapshot = $this->storage->snapshot($chain, $definition['fields']);
        return [
            'module' => $module,
            'scope' => $scope,
            'scope_id' => $scopeId,
            'schema' => $this->getSchema($definition, $snapshot),
            'local' => isset($definition['profile']),
            'current' => $this->publicSnapshot($snapshot),
        ];
    }

    private function publicSnapshot(array $snapshot): array
    {
        return array_map(static function (array $state): array {
            unset($state['rows']);
            return $state;
        }, $snapshot);
    }

    public function preview(
        string $module,
        string $scope,
        int $scopeId,
        array $changes,
        ?array $expected = null
    ): array {
        $adminId = $this->access->adminId();
        $definition = $this->getDefinition($module, $scope);
        $plan = $this->storage->transaction(function () use (
            $module, $scope, $scopeId, $changes, $definition, $adminId, $expected
        ) {
            $chain = $this->storage->scopeChain($scope, $scopeId, true);
            $before = $this->storage->snapshot($chain, $definition['fields'], true);
            // Compare every input to the recommendation, including fields used only as conditions.
            if ($expected !== null && (
                ($expected['module'] ?? null) !== $module
                || ($expected['scope'] ?? null) !== $scope
                || ($expected['scope_id'] ?? null) !== $scopeId
                || ($expected['current'] ?? null) !== $this->publicSnapshot($before)
                || (array)($expected['schema']['properties'] ?? []) !== (array)$this->getSchema($definition, $before)['properties']
            )) {
                throw new LocalizedException(__('Settings changed during the request. Review the current values and ask again.'));
            }
            $this->validateChanges($module, $scope, $scopeId, $definition, $before, $changes);
            if ($expected !== null) {
                foreach ($changes as $field => $value) {
                    if ($before[$field]['value'] === $value) {
                        throw new LocalizedException(__('The proposal repeats a current value. Review the settings and ask again.'));
                    }
                }
            }

            foreach ($changes as $alias => $value) {
                if ($definition['fields'][$alias]['schema']['type'] === 'number') {
                    $changes[$alias] = (float) $value;
                }
            }

            // Reapplying an inherited value should leave inheritance intact.
            $changes = array_filter(
                $changes,
                static fn (mixed $value, string $key): bool => $before[$key]['value'] !== $value,
                ARRAY_FILTER_USE_BOTH,
            );
            if ($changes === []) {
                throw new LocalizedException(__('The proposed values are already active.'));
            }

            ksort($changes);
            $now = time();
            $plan = [
                'action_id' => bin2hex(random_bytes(16)),
                'admin_id' => $adminId,
                'module' => $module,
                'scope' => $scope,
                'scope_id' => $scopeId,
                'status' => 'pending',
                'created_at' => $now,
                'expires_at' => $now + self::PREVIEW_LIFETIME,
                'refresh_pending' => false,
                'payload' => [
                    'definition' => $definition,
                    'chain' => $chain,
                    'before' => $before,
                    'requested' => $changes,
                    'changes' => $this->describeChanges($definition, $before, $changes),
                ],
            ];
            $this->storage->insertPlan($plan);
            return $plan;
        });

        return $this->output($plan);
    }

    public function history(string $module, string $scope, int $scopeId): array
    {
        $adminId = $this->access->adminId();
        $this->getDefinition($module, $scope);
        $this->storage->scopeChain($scope, $scopeId);
        return array_map($this->output(...), $this->storage->getHistory($adminId, $module, $scope, $scopeId, time()));
    }

    public function apply(string $id): array
    {
        return $this->transition($id, false);
    }

    public function rollback(string $id): array
    {
        return $this->transition($id, true);
    }

    private function transition(string $id, bool $rollback): array
    {
        $adminId = $this->access->adminId();
        if (!preg_match('/^[0-9a-f]{32}$/D', $id)) {
            throw new LocalizedException(__('This configuration plan is unavailable.'));
        }

        $expected = $rollback ? 'applied' : 'pending';
        $completed = $rollback ? 'rolled_back' : 'applied';
        $plan = $this->storage->transaction(function () use ($id, $adminId, $rollback, $expected, $completed) {
            $plan = $this->storage->getPlan($id, $adminId);
            $module = $plan['module'];
            $scope = $plan['scope'];
            $scopeId = $plan['scope_id'];
            $payload = $plan['payload'];
            $definition = $this->getDefinition($module, $scope);
            $chain = $this->storage->scopeChain($scope, $scopeId, true);
            if ($plan['status'] === $completed && $plan['refresh_pending']) {
                return $plan;
            }
            if ($plan['status'] !== $expected || (!$rollback && $plan['expires_at'] <= time())) {
                throw new LocalizedException(__('This configuration plan has expired or has already been used.'));
            }
            if ($definition !== $payload['definition'] || $chain !== $payload['chain']) {
                throw new LocalizedException(__('The module or scope changed after this plan was created.'));
            }

            $fields = $definition['fields'];
            $current = $this->storage->snapshot($chain, $fields, true);
            $before = $payload['before'];
            $requested = $payload['requested'];
            $target = end($chain);
            $baseline = $rollback ? $payload['applied'] : $before;
            if ($current !== $baseline) {
                throw new LocalizedException(__('Configuration changed after this plan was created or applied.'));
            }

            if ($rollback) {
                $restored = array_intersect_key($this->getValues($before), $requested);
                $this->registry->validateDependencies($module, $scope, $scopeId, $this->getValues($current), $restored);
                $this->storage->restoreValues($target, $fields, $requested, $before, $current);
                $actual = $this->storage->snapshot($chain, $fields, true);
                foreach ($restored as $alias => $value) {
                    $previousRow = end($before[$alias]['rows']);
                    $restoredRow = end($actual[$alias]['rows']);
                    if ($actual[$alias]['value'] !== $value
                        || $actual[$alias]['inherited'] !== $before[$alias]['inherited']
                        || ($previousRow === null) !== ($restoredRow === null)
                        || ($previousRow['value'] ?? null) !== ($restoredRow['value'] ?? null)
                    ) {
                        throw new LocalizedException(__('The previous configuration could not be restored.'));
                    }
                }
                $payload['rollback_changes'] = $this->describeChanges($definition, $current, $restored, $actual);
            } else {
                $this->validateChanges($module, $scope, $scopeId, $definition, $current, $requested);
                if ($plan['expires_at'] <= time()) {
                    throw new LocalizedException(__('This configuration plan has expired.'));
                }
                $this->storage->setValues($target, $fields, $requested, $before);
                $payload['applied'] = $this->storage->snapshot($chain, $fields, true);
                foreach ($requested as $alias => $value) {
                    if ($payload['applied'][$alias]['value'] !== $value || $payload['applied'][$alias]['inherited']) {
                        throw new LocalizedException(__('The requested configuration could not be saved.'));
                    }
                }
            }

            $updates = [
                'status' => $completed,
                'refresh_pending' => true,
                $rollback ? 'rolled_back_at' : 'applied_at' => time(),
                'payload' => $payload,
            ];
            if (!$this->storage->updatePlan($plan, $expected, $updates)) {
                throw new LocalizedException(__('This configuration plan was updated by another request.'));
            }

            return array_replace($plan, $updates);
        });

        return $this->output($this->refreshRuntime($plan));
    }

    private function getDefinition(string $module, string $scope): array
    {
        $definition = $this->registry->get($module, $scope);
        $this->access->requireModuleAccess($definition['acl']);
        return $definition;
    }

    private function getSchema(array $definition, array $snapshot): array
    {
        $writable = array_filter($snapshot, static fn (array $field): bool => $field['writable']);
        return $this->registry->schema(array_intersect_key($definition['fields'], $writable));
    }

    private function validateChanges(
        string $module,
        string $scope,
        int $scopeId,
        array $definition,
        array $snapshot,
        array $changes,
    ): void {
        $this->registry->validate(
            $module,
            $scope,
            $scopeId,
            $this->getSchema($definition, $snapshot),
            $this->getValues($snapshot),
            $changes,
        );
    }

    private function getValues(array $snapshot): array
    {
        return array_map(static fn (array $field): mixed => $field['value'], $snapshot);
    }

    private function describeChanges(array $definition, array $before, array $changes, array $after = []): array
    {
        $visible = [];
        foreach ($changes as $alias => $value) {
            $visible[] = [
                'field' => $alias,
                'label' => $definition['fields'][$alias]['schema']['title'] ?? $alias,
                'before' => $before[$alias]['value'],
                'after' => $value,
                'before_inherited' => $before[$alias]['inherited'],
                'after_inherited' => $after[$alias]['inherited'] ?? false,
            ];
        }
        return $visible;
    }

    private function refreshRuntime(array $plan): array
    {
        try {
            $this->appConfig->reinit();
            $available = $this->cacheTypes->getTypes();
            foreach ($plan['payload']['definition']['cache_types'] as $type) {
                if (isset($available[$type])) {
                    $this->cacheTypes->cleanType($type);
                }
            }
            if ($plan['module'] === 'KramKit_LayerNavigation') {
                $chain = array_column($plan['payload']['chain'], 'code', 'type');
                $this->events->dispatch('admin_system_config_changed_section_kramkit_navigation', [
                    'website' => $chain['websites'] ?? null,
                    'store' => $chain['stores'] ?? null,
                    'changed_paths' => array_column(array_intersect_key(
                        $plan['payload']['definition']['fields'],
                        $plan['payload']['requested']
                    ), 'path'),
                ]);
            }
            $this->consumerSignal->put();
            if ($this->storage->updatePlan($plan, $plan['status'], ['refresh_pending' => false])) {
                $plan['refresh_pending'] = false;
            }
        } catch (\Throwable $failure) {
            $this->logger->warning('Assistant configuration was saved with a pending runtime refresh.', [
                'action_id' => $plan['action_id'],
                'exception_type' => $failure::class,
            ]);
        }
        return $plan;
    }

    private function output(array $plan): array
    {
        return [
            'id' => $plan['action_id'],
            'module' => $plan['module'],
            'scope' => $plan['scope'],
            'scope_id' => $plan['scope_id'],
            'status' => $plan['status'],
            'expires_at' => $plan['expires_at'],
            'refresh_pending' => $plan['refresh_pending'],
            'changes' => $plan['payload']['rollback_changes'] ?? $plan['payload']['changes'],
        ];
    }
}
