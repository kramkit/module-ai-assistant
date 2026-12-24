<?php
declare(strict_types=1);

namespace KramKit\AiAssistant\Model\Action;

use Magento\Config\App\Config\Source\ModularConfigSource;
use Magento\Config\Model\Config\Reader\Source\Deployed\SettingChecker;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Exception\LocalizedException;

class Storage
{
    private const AUDIT_TABLE = 'kramkit_assistant_config_action';

    public function __construct(
        private readonly ResourceConnection $resources,
        private readonly ModularConfigSource $modularConfig,
        private readonly SettingChecker $deploymentSettings,
        private readonly DeploymentConfig $deploymentConfig,
        private readonly ScopeConfigInterface $config,
    ) {
    }

    public function transaction(callable $operation): mixed
    {
        $connection = $this->connection();
        if ($connection->getTransactionLevel() !== 0) {
            throw new \LogicException('Assistant configuration needs its own database transaction.');
        }

        // Lock missing configuration keys as well as existing rows, even on READ COMMITTED installations.
        $connection->query('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $connection->beginTransaction();
        try {
            $result = $operation();
            $connection->commit();
            return $result;
        } catch (\Throwable $failure) {
            $connection->rollBack();
            throw $failure;
        }
    }

    public function scopeChain(string $scope, int $scopeId, bool $lock = false): array
    {
        $chain = [['type' => 'default', 'id' => 0, 'code' => null]];
        if ($scope === 'default' && $scopeId === 0) {
            return $chain;
        }
        if ($scopeId <= 0 || !in_array($scope, ['stores', 'websites'], true)) {
            throw new LocalizedException(__('Select a valid configuration scope.'));
        }

        $connection = $this->connection();
        $store = null;
        $websiteId = $scopeId;
        if ($scope === 'stores') {
            $select = $connection->select()->from($this->resources->getTableName('store'), ['website_id', 'code'])
                ->where('store_id = ?', $scopeId)
                ->forUpdate($lock);
            $store = $connection->fetchRow($select);
            if (!$store) {
                throw new LocalizedException(__('The selected store view is unavailable.'));
            }
            $websiteId = (int) $store['website_id'];
        }

        $select = $connection->select()->from($this->resources->getTableName('store_website'), ['code'])
            ->where('website_id = ?', $websiteId)
            ->forUpdate($lock);
        $website = $connection->fetchRow($select);
        if (!$website || $websiteId <= 0) {
            throw new LocalizedException(__('The selected website is unavailable.'));
        }

        $chain[] = ['type' => 'websites', 'id' => $websiteId, 'code' => $website['code']];
        if ($store !== null) {
            $chain[] = ['type' => 'stores', 'id' => $scopeId, 'code' => $store['code']];
        }
        return $chain;
    }

    public function snapshot(array $chain, array $fields, bool $lock = false): array
    {
        $connection = $this->connection();
        $configTable = $this->resources->getTableName('core_config_data');
        $modular = $this->modularConfig->get();
        $target = end($chain);
        $snapshot = [];

        foreach ($fields as $alias => $field) {
            $path = $field['path'];
            $rows = [];
            $value = null;
            $locked = false;
            $isScopedValue = false;
            foreach ($chain as $level) {
                $select = $connection->select()->from($configTable, ['config_id', 'value', 'updated_at'])
                    ->where('scope = ?', $level['type'])
                    ->where('scope_id = ?', $level['id'])
                    ->where('path = ?', $path)
                    ->forUpdate($lock);
                $row = $connection->fetchRow($select) ?: null;
                if ($row !== null) {
                    $row['config_id'] = (int) $row['config_id'];
                }
                $rows[] = $row;

                $isLockedHere = $this->isDeploymentManaged($level, $path);
                $locked = $locked || $isLockedHere;
                $modularValue = $this->getModularValue($modular, $level, $path);
                $isScopedValue = $row !== null || $modularValue !== null || $isLockedHere;
                if ($row !== null) {
                    $value = $row['value'];
                } elseif ($modularValue !== null) {
                    $value = $modularValue;
                }
            }
            if ($locked) {
                $value = $this->config->getValue($path, $target['type'], $target['code']);
            }

            $snapshot[$alias] = [
                'value' => $this->decodeValue($value, $field['schema']['type']),
                'inherited' => $target['id'] !== 0 && !$isScopedValue,
                'writable' => !$locked,
                'rows' => $rows,
            ];
        }
        return $snapshot;
    }

    public function setValues(array $target, array $fields, array $changes, array $before): void
    {
        foreach ($changes as $alias => $value) {
            $previous = end($before[$alias]['rows']);
            $this->writeValue(
                $target,
                $fields[$alias]['path'],
                $previous,
                $this->encodeValue($value),
                false,
            );
        }
    }

    public function restoreValues(array $target, array $fields, array $changes, array $before, array $current): void
    {
        foreach (array_keys($changes) as $alias) {
            $original = end($before[$alias]['rows']);
            $latest = end($current[$alias]['rows']);
            $this->writeValue($target, $fields[$alias]['path'], $latest, $original['value'] ?? null, $original === null);
        }
    }

    public function insertPlan(array $plan): void
    {
        $plan['payload'] = $this->encodePayload($plan['payload']);
        $this->connection()->insert($this->auditTable(), $plan);
    }

    public function getPlan(string $id, int $adminId): array
    {
        $connection = $this->connection();
        $select = $connection->select()->from($this->auditTable())
            ->where('action_id = ?', $id)
            ->where('admin_id = ?', $adminId)
            ->forUpdate(true);
        $plan = $connection->fetchRow($select);
        if (!$plan) {
            throw new LocalizedException(__('This configuration plan is unavailable.'));
        }
        return $this->decodePlan($plan);
    }

    public function getHistory(int $adminId, string $module, string $scope, int $scopeId, int $now): array
    {
        $connection = $this->connection();
        $select = $connection->select()->from($this->auditTable())
            ->where('admin_id = ?', $adminId)
            ->where('module = ?', $module)
            ->where('scope = ?', $scope)
            ->where('scope_id = ?', $scopeId)
            ->where('status != ? OR expires_at > ' . $now, 'pending')
            ->order(['created_at DESC', 'action_id DESC'])
            ->limit(5);
        return array_map($this->decodePlan(...), $connection->fetchAll($select));
    }

    public function updatePlan(array $plan, string $expectedStatus, array $updates): bool
    {
        if (isset($updates['payload'])) {
            $updates['payload'] = $this->encodePayload($updates['payload']);
        }
        return $this->connection()->update($this->auditTable(), $updates, [
            'action_id = ?' => $plan['action_id'],
            'status = ?' => $expectedStatus,
        ]) === 1;
    }

    private function writeValue(array $target, string $path, ?array $row, ?string $value, bool $delete): void
    {
        $connection = $this->connection();
        $table = $this->resources->getTableName('core_config_data');
        if ($row === null && !$delete) {
            $connection->insert($table, [
                'scope' => $target['type'],
                'scope_id' => $target['id'],
                'path' => $path,
                'value' => $value,
            ]);
        } elseif ($row !== null && $delete) {
            $connection->delete($table, ['config_id = ?' => $row['config_id']]);
        } elseif ($row !== null) {
            $connection->update($table, ['value' => $value], ['config_id = ?' => $row['config_id']]);
        }
    }

    private function getModularValue(array $modular, array $level, string $path): mixed
    {
        $value = $modular[$level['type']] ?? [];
        if ($level['id'] !== 0) {
            $value = $value[$level['code']] ?? [];
        }
        foreach (explode('/', $path) as $segment) {
            if (!is_array($value) || !array_key_exists($segment, $value)) {
                return null;
            }
            $value = $value[$segment];
        }
        return $value;
    }

    private function isDeploymentManaged(array $level, string $path): bool
    {
        $prefix = 'system/' . $level['type'];
        if ($level['code'] !== null) {
            $prefix .= '/' . $level['code'];
        }
        return $this->deploymentConfig->get($prefix . '/' . $path) !== null
            || $this->deploymentSettings->getPlaceholderValue($path, $level['type'], $level['code']) !== null;
    }

    private function decodeValue(mixed $value, string $type): bool|float|int|string|null
    {
        if ($type === 'boolean') {
            return (bool) $value;
        }
        if (!is_scalar($value)) {
            return null;
        }
        return match ($type) {
            'integer' => (int) $value,
            'number' => (float) $value,
            default => (string) $value,
        };
    }

    private function encodeValue(bool|float|int|string $value): string
    {
        return match (true) {
            is_bool($value) => $value ? '1' : '0',
            is_float($value) => json_encode($value, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION),
            default => (string) $value,
        };
    }

    private function decodePlan(array $plan): array
    {
        $plan['scope_id'] = (int) $plan['scope_id'];
        $plan['expires_at'] = (int) $plan['expires_at'];
        $plan['refresh_pending'] = (bool) $plan['refresh_pending'];
        $plan['payload'] = json_decode($plan['payload'], true, 512, JSON_THROW_ON_ERROR);
        return $plan;
    }

    private function encodePayload(array $payload): string
    {
        return json_encode($payload, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
    }

    private function auditTable(): string
    {
        return $this->resources->getTableName(self::AUDIT_TABLE);
    }

    private function connection(): AdapterInterface
    {
        return $this->resources->getConnection();
    }
}
