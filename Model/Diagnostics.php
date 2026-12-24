<?php
declare(strict_types=1);

namespace KramKit\AiAssistant\Model;

use Magento\Backend\Model\Auth\Session;
use Magento\Cron\Model\ResourceModel\Schedule\CollectionFactory as Schedules;
use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Indexer\IndexMutexInterface;
use Magento\Framework\Indexer\IndexerRegistry;
use Magento\Framework\Indexer\StateInterface;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Indexer\Model\Indexer\CollectionFactory as Indexers;
use Psr\Log\LoggerInterface;

class Diagnostics
{
    private const CACHES = ['layout', 'block_html', 'translate'];
    private const INDEXES = ['catalog_category_product', 'catalog_product_category', 'catalog_product_price'];

    public function __construct(
        private readonly Schedules $schedules,
        private readonly Indexers $indexes,
        private readonly IndexerRegistry $registry,
        private readonly TypeListInterface $cache,
        private readonly AuthorizationInterface $acl,
        private readonly Session $session,
        private readonly Access $access,
        private readonly LockManagerInterface $lock,
        private readonly IndexMutexInterface $mutex,
        private readonly Review $review,
        private readonly LoggerInterface $logger
    ) {
    }

    public function report(): array
    {
        $this->access->requirePermission('diagnostics');
        $latest = $this->schedules->create()->addFieldToFilter('status', 'success')
            ->setOrder('finished_at', 'DESC')->setPageSize(1)->getFirstItem()->getFinishedAt();
        $result = ['last_success_utc' => $latest, 'indexes' => [], 'caches' => [], 'actions' => []];
        if ($this->acl->isAllowed('Magento_Indexer::index')) {
            foreach ($this->indexes->create()->getItems() as $index) {
                $id = $index->getId();
                $result['indexes'][$id] = $index->getStatus();
                if ($this->canMaintain('index', $id) && $index->getStatus() === StateInterface::STATUS_VALID) {
                    $result['actions'][] = 'index/' . $id;
                }
            }
        }
        if ($this->acl->isAllowed('Magento_Backend::cache')) {
            $invalid = $this->cache->getInvalidated();
            foreach ($this->cache->getTypes() as $id => $type) {
                $result['caches'][$id] = !$type->getStatus() ? 'disabled' : (isset($invalid[$id]) ? 'invalidated' : 'enabled');
                if ($type->getStatus() && $this->canMaintain('cache', $id)) {
                    $result['actions'][] = 'cache/' . $id;
                }
            }
        }
        $result['guidance'] = (new HealthGuidance())->build($result, time());
        return $result;
    }

    public function preview(string $target): array
    {
        if (!in_array($target, $this->report()['actions'], true)) {
            throw new LocalizedException(__('This maintenance operation is unavailable.'));
        }
        [$type, $id] = explode('/', $target);
        return [
            'review' => $this->review->issue('maintenance', [$type, $id]),
            'description' => (string)($type === 'cache'
                ? __('Clean the %1 cache for all stores. The next requests may take longer.', $id)
                : __('Invalidate %1 for all stores. Magento cron will rebuild the index. This may increase load.', $id)),
        ];
    }

    public function execute(string $review): array
    {
        [$type, $id] = $this->review->consume('maintenance', $review);
        $this->access->requirePermission('diagnostics');
        if (!$this->canMaintain($type, $id) || !$this->lock->lock('kramkit_assistant_maintenance', 0)) {
            throw new LocalizedException(__('Maintenance is unavailable or another operation is active.'));
        }
        $audit = ['actor' => (int)$this->session->getUser()->getId(), 'type' => $type, 'target' => $id];
        try {
            $this->logger->info('KramKit maintenance confirmed.', $audit);
            if ($type === 'cache') {
                $cache = $this->cache->getTypes()[$id] ?? null;
                if (!$cache || !$cache->getStatus()) {
                    throw new LocalizedException(__('This cache type is unavailable.'));
                }
                $this->cache->cleanType($id);
                $message = __('Cleaned the %1 cache.', $id);
            } else {
                $this->mutex->execute($id, function () use ($id): void {
                    $indexer = $this->registry->get($id);
                    if ($indexer->getStatus() !== StateInterface::STATUS_VALID) {
                        throw new LocalizedException(__('The index status changed. Run diagnostics again.'));
                    }
                    $indexer->invalidate();
                });
                $message = __('Marked %1 for reindexing. Check the status after cron runs.', $id);
            }
            $this->logger->info('KramKit maintenance request completed.', $audit);
            return ['answer' => (string)$message];
        } catch (\Throwable $error) {
            $this->logger->warning('KramKit maintenance request failed.', $audit);
            throw $error;
        } finally {
            $this->lock->unlock('kramkit_assistant_maintenance');
        }
    }

    private function canMaintain(string $type, string $id): bool
    {
        return $this->access->allowed('maintain') && match ($type) {
            'cache' => in_array($id, self::CACHES, true) && $this->acl->isAllowed('Magento_Backend::cache')
                && $this->acl->isAllowed('Magento_Backend::refresh_cache_type'),
            'index' => in_array($id, self::INDEXES, true) && $this->acl->isAllowed('Magento_Indexer::index')
                && $this->acl->isAllowed('Magento_Indexer::invalidate'),
            default => false,
        };
    }
}
