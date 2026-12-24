<?php
declare(strict_types=1);

namespace KramKit\AiAssistant\Model;

use Magento\Backend\Model\Auth\Session;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Module\Dir\Reader;

class LocalRecommendations
{
    public function __construct(
        private readonly Access $access,
        private readonly ResourceConnection $resources,
        private readonly Session $session,
        private readonly Reader $reader,
        private readonly RecommendationPolicy $policy
    ) {
    }

    /** Explicitly related products only; payment connectors are never inferred. */
    public function candidate(string $module, array $installed): ?array
    {
        $related = [
            'KramKit_Checkout' => ['KramKit_CheckoutInsights', (string)__('Explore optional checkout layout experiments alongside your installed checkout.')],
            'KramKit_ElasticSearch' => ['KramKit_LayerNavigation', (string)__('Explore layered navigation alongside your installed catalog search.')],
            'KramKit_Blog' => ['KramKit_SeoSuite', (string)__('Explore search optimization alongside your installed blog.')],
        ];
        $relation = $related[$module] ?? null;
        $target = $relation[0] ?? null;
        if (!$target || !array_key_exists($module, $installed) || array_key_exists($target, $installed)) {
            return null;
        }
        $path = $this->reader->getModuleDir('etc', 'KramKit_AiAssistant') . '/products.json';
        $catalog = json_decode((string)file_get_contents($path), true, 8, JSON_THROW_ON_ERROR);
        foreach ($catalog as $product) {
            if (($product['module'] ?? null) === $target) {
                return ['id' => $target, 'type' => 'product', 'module' => $target, 'local_score' => 90,
                    'title' => $product['name'], 'text' => $product['summary'], 'reason' => $relation[1]];
            }
        }
        return null;
    }

    public function offer(string $module, array $installed): ?array
    {
        if (!$this->access->flag('recommendations')) {
            return null;
        }
        $candidate = $this->candidate($module, $installed);
        if (!$candidate) {
            return null;
        }
        $connection = $this->resources->getConnection();
        $table = $this->resources->getTableName('kramkit_assistant_offer_state');
        $sessionId = (string)$this->session->getSessionId();
        if ($sessionId === '' || $connection->getTransactionLevel() !== 0) {
            return null;
        }
        $now = time();
        $month = gmdate('Y-m', $now);
        $connection->beginTransaction();
        try {
            $connection->insertOnDuplicate($table, ['id' => 1, 'month' => '', 'month_count' => 0, 'last_product' => 0], ['id']);
            $row = $connection->fetchRow($connection->select()->from($table)->where('id = ?', 1)->forUpdate(true));
            $shown = (bool)$this->session->getData('kramkit_local_offer_shown');
            $history = [
                'opt_in' => $this->access->flag('recommendations'),
                'session_shown' => $shown,
                'month_count' => $row['month'] === $month ? (int)$row['month_count'] : 0,
                'last_product' => (int)$row['last_product'],
            ];
            if (!$this->policy->eligible($candidate, $history, $installed, $now)) {
                $connection->commit();
                return null;
            }
            $connection->update($table, ['month' => $month, 'month_count' => $history['month_count'] + 1,
                'last_product' => $now], ['id = ?' => 1]);
            $connection->commit();
            $this->session->setData('kramkit_local_offer_shown', true);
            return ['title' => $candidate['title'], 'text' => $candidate['text'], 'reason' => $candidate['reason'], 'context' => $module];
        } catch (\Throwable $error) {
            $connection->rollBack();
            throw $error;
        }
    }
}
