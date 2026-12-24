<?php
declare(strict_types=1);

namespace KramKit\AiAssistant\Model;

use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ProductMetadataInterface;
use Magento\Framework\AuthorizationInterface;
use Magento\Store\Model\StoreManagerInterface;

class StoreProfile
{
    public function __construct(
        private readonly ProductMetadataInterface $platform,
        private readonly StoreManagerInterface $stores,
        private readonly ScopeConfigInterface $config,
        private readonly CollectionFactory $products,
        private readonly AuthorizationInterface $acl
    ) {
    }

    public function build(array $page, bool $configuration): array
    {
        $result = [
            'magento' => $this->platform->getVersion(),
            'edition' => $this->platform->getEdition(),
            'scope' => $page['scope'],
            'editing' => $page['editing'],
        ];
        if (!$configuration) {
            return $result;
        }
        $store = $page['scope'] === 'stores' ? $this->stores->getStore($page['scope_id']) : null;
        $website = $store ? $store->getWebsiteId() : ($page['scope'] === 'websites' ? $page['scope_id'] : null);
        $views = array_filter(
            $this->stores->getStores(),
            static fn ($view) => $view->isActive() && (!$website || $website == $view->getWebsiteId())
                && (!$store || $view->getId() == $store->getId())
        );
        $result['active_views'] = count($views);
        foreach (['locale' => 'general/locale/code', 'currency' => 'currency/options/default'] as $key => $path) {
            $values = [];
            foreach ($views as $view) {
                $value = (string)$this->config->getValue($path, 'stores', $view->getId());
                if (preg_match('/^[a-z]{2,3}_[A-Z]{2}$|^[A-Z]{3}$/D', $value)) {
                    $values[] = $value;
                }
            }
            $result[$key] = array_slice(array_values(array_unique($values)), 0, 12);
        }
        if ($this->acl->isAllowed('Magento_Catalog::products')) {
            $catalog = $this->products->create();
            if ($website) {
                $catalog->addWebsiteFilter((int)$website);
            }
            $count = $catalog->getSize();
            $result['catalog_products'] = match (true) {
                $count === 0 => 'empty',
                $count <= 100 => '1-100',
                $count <= 10000 => '101-10000',
                default => '10001+',
            };
        }
        return $result;
    }
}
