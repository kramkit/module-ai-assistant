<?php
declare(strict_types=1);

namespace KramKit\AiAssistant\Model;

use KramKit\AiAssistant\Model\Action\Engine;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ProductMetadataInterface;
use Magento\Framework\App\State;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\View\Design\Theme\ThemeProviderInterface;

/** A reviewed snapshot for one support ticket. Never accept diagnostic values from the browser. */
class TicketDiagnostics
{
    private const CACHES = ['config', 'layout', 'block_html', 'full_page', 'translate'];
    private const INDEXES = [
        'catalog_category_product', 'catalog_product_category', 'catalog_product_price', 'catalogsearch_fulltext',
    ];

    public function __construct(
        private readonly ProductMetadataInterface $platform,
        private readonly State $state,
        private readonly ScopeConfigInterface $config,
        private readonly ThemeProviderInterface $themes,
        private readonly Access $access,
        private readonly AuthorizationInterface $acl,
        private readonly Diagnostics $health,
        private readonly Engine $engine
    ) {
    }

    public static function release(mixed $value): ?string
    {
        return is_string($value) && strlen($value) <= 40
            && preg_match('/^v?[0-9]{1,9}(?:\.[0-9]{1,9}){2,3}(?:[-+][a-zA-Z0-9][a-zA-Z0-9.+-]*)?$/D', $value)
            ? $value : null;
    }

    public function capture(array $page, array $installed): array
    {
        $modules = [];
        foreach ($installed as $name => $version) {
            if (is_string($name) && preg_match('/^KramKit_[A-Za-z0-9]{1,132}$/D', $name)) {
                $modules[$name] = self::release($version);
            }
        }
        if (!$modules || count($modules) > 128) {
            throw new LocalizedException(__('Module details are unavailable. Review the ticket without diagnostics.'));
        }
        ksort($modules);
        $scope = $page['scope'];
        $snapshot = [
            'modules' => $modules,
            'php' => PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . '.' . PHP_RELEASE_VERSION,
            'mode' => $this->state->getMode(),
            'scope' => $scope,
        ];
        $edition = $this->platform->getEdition();
        if (in_array($edition, ['Community', 'Enterprise', 'B2B'], true)) {
            $snapshot['edition'] = $edition;
        }
        if (preg_match('/^[a-zA-Z0-9_]{1,120}$/D', $page['page'])) {
            $snapshot['page'] = $page['page'];
        }
        $scopeId = $scope === 'default' ? null : (int)$page['scope_id'];
        try {
            $locale = $this->config->getValue('general/locale/code', $scope, $scopeId);
            $currency = $this->config->getValue('currency/options/default', $scope, $scopeId);
            if (is_string($locale) && preg_match('/^[a-z]{2,3}_[A-Z]{2}$/D', $locale)) {
                $snapshot['locale'] = $locale;
            }
            if (is_string($currency) && preg_match('/^[A-Z]{3}$/D', $currency)) {
                $snapshot['currency'] = $currency;
            }
            $id = $this->config->getValue('design/theme/theme_id', $scope, $scopeId);
            if (is_numeric($id) && (int)$id > 0) {
                $theme = $this->themes->getThemeById((int)$id);
                $path = $theme && $theme->getArea() === 'frontend' ? $theme->getThemePath() : null;
                if (is_string($path) && strlen($path) <= 140
                    && preg_match('~^[A-Za-z0-9][A-Za-z0-9_.-]*/[A-Za-z0-9][A-Za-z0-9_.-]*$~D', $path)
                ) {
                    $snapshot['theme'] = $path;
                }
            }
        } catch (\Exception) {
            // An unavailable store view or theme must not prevent reporting the problem.
        }
        if (isset($modules[$page['module']]) && $this->access->allowed('apply')) {
            try {
                $caps = $this->engine->capabilities($page['module'], $scope, (int)$scopeId);
                foreach ($caps['current'] as $alias => $field) {
                    if (is_bool($field['value']) && preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $alias)) {
                        $snapshot['settings'][$alias] = $field['value'];
                    }
                }
            } catch (\Exception) {
                // Only supported settings visible to this administrator can enter the review.
            }
        }
        if ($this->access->allowed('diagnostics')) {
            try {
                $snapshot += $this->healthSummary($this->health->report());
            } catch (\Exception) {
                // A failing health check must never expose its exception or raw logs in the ticket.
            }
        }
        return $snapshot;
    }

    public function checkAccess(array $context): void
    {
        $snapshot = $context['diagnostics'] ?? [];
        if (isset($snapshot['settings'])
            && !$this->engine->available([$context['module']], $snapshot['scope'])
        ) {
            throw new LocalizedException(__('Your permissions changed. Review the support message again.'));
        }
        if (isset($snapshot['cron']) || isset($snapshot['caches']) || isset($snapshot['indexes'])) {
            $this->access->requirePermission('diagnostics');
        }
        if ((isset($snapshot['caches']) && !$this->acl->isAllowed('Magento_Backend::cache'))
            || (isset($snapshot['indexes']) && !$this->acl->isAllowed('Magento_Indexer::index'))
        ) {
            throw new LocalizedException(__('Your permissions changed. Review the support message again.'));
        }
    }

    private function healthSummary(array $report): array
    {
        $last = $report['last_success_utc'] ?? null;
        $time = is_string($last) && $last !== '' ? strtotime($last . ' UTC') : false;
        $result = ['cron' => $time === false || $time > time() ? 'unknown'
            : (time() - $time > 86400 ? 'overdue' : 'recent')];
        foreach ([
            'caches' => [self::CACHES, ['enabled', 'disabled', 'invalidated']],
            'indexes' => [self::INDEXES, ['valid', 'invalid', 'working', 'suspended']],
        ] as $group => [$keys, $values]) {
            foreach ($keys as $key) {
                $value = $report[$group][$key] ?? null;
                if (in_array($value, $values, true)) {
                    $result[$group][$key] = $value;
                }
            }
        }
        return $result;
    }
}
