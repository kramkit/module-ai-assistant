<?php
declare(strict_types=1);

namespace KramKit\AiAssistant\Model;

use Magento\Backend\Model\Auth\Session;
use Magento\Config\Model\Config\Structure;
use Magento\Framework\App\Request\Http;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Module\ModuleListInterface;
use Magento\Framework\View\LayoutInterface;
use Magento\Store\Model\StoreManagerInterface;

class PageContext
{
    public function __construct(
        private readonly Http $request,
        private readonly Access $access,
        private readonly Session $session,
        private readonly Structure $sections,
        private readonly ModuleListInterface $modules,
        private readonly StoreManagerInterface $stores
    ) {
    }

    public function capture(LayoutInterface $layout): ?array
    {
        if (!$this->access->allowed('use')) {
            return null;
        }
        $page = $this->request->getFullActionName();
        $module = (string)$this->request->getControllerModule();
        if ($page === 'adminhtml_system_config_edit') {
            $section = (string)$this->request->getParam('section');
            if (str_starts_with($section, 'kramkit_')) {
                $element = $this->sections->getElement($section);
                if (!$element->isAllowed()) {
                    return null;
                }
                $module = explode('::', $element->getData()['resource'] ?? '')[0];
            }
        }
        if (!$this->isProduct($module)) {
            $module = '';
            foreach ($layout->getAllBlocks() as $block) {
                $owner = (string)$block->getModuleName();
                if (!$this->isProduct($owner) && method_exists($block, 'getTemplate')) {
                    $owner = explode('::', (string)$block->getTemplate())[0];
                }
                if ($this->isProduct($owner) && $owner !== 'KramKit_AiAssistant') {
                    $module = $owner;
                    break;
                }
            }
        }
        if ($module === '' && !$this->access->flag('all_pages')) {
            return null;
        }
        [$scope, $scopeId] = $this->scope();
        $context = [
            'page' => preg_match('/^[a-z0-9_]{1,120}$/iD', $page) ? $page : 'adminhtml',
            'module' => $module,
            'scope' => $scope,
            'scope_id' => $scopeId,
            'editing' => (int)$this->request->getParam('id') > 0,
            'owner' => (int)$this->session->getUser()->getId(),
            'expires' => time() + 1800,
        ];
        return $this->issue($context);
    }

    public function selectProduct(array $page, string $module): array
    {
        $page['module'] = $module;
        $page['editing'] = false;
        $page['page'] = 'kramkit_assistant_settings';
        return $this->issue($page);
    }

    private function issue(array $context): array
    {
        $key = bin2hex(random_bytes(16));
        $pages = (array)$this->session->getData('kramkit_assistant_pages');
        $pages[$key] = $context;
        $this->session->setData('kramkit_assistant_pages', array_slice($pages, -16, null, true));
        return ['token' => $key] + $context;
    }

    public function resolve(string $key): array
    {
        $this->access->requirePermission('use');
        $pages = (array)$this->session->getData('kramkit_assistant_pages');
        $page = $pages[$key] ?? null;
        if (!$page || $page['owner'] !== (int)$this->session->getUser()->getId()
            || $page['expires'] <= time()
            || ($page['module'] === '' ? !$this->access->flag('all_pages') : !$this->isProduct($page['module']))
        ) {
            throw new LocalizedException(__('Reload this Admin page to start a new Assistant session.'));
        }
        return $page;
    }

    private function isProduct(string $name): bool
    {
        return str_starts_with($name, 'KramKit_') && $this->modules->has($name);
    }

    private function scope(): array
    {
        foreach (['store' => 'stores', 'website' => 'websites'] as $param => $scope) {
            $value = $this->request->getParam($param);
            if ($value === null || $value === '' || $value === '0' || $value === 0) {
                continue;
            }
            if (!is_scalar($value) || !ctype_digit((string)$value)) {
                throw new LocalizedException(__('Choose a valid store scope.'));
            }
            $entity = $param === 'store' ? $this->stores->getStore((int)$value)
                : $this->stores->getWebsite((int)$value);
            if ((int)$entity->getId() < 1) {
                throw new LocalizedException(__('Choose a valid store scope.'));
            }
            return [$scope, (int)$entity->getId()];
        }
        return ['default', 0];
    }
}
