<?php
declare(strict_types=1);

namespace KramKit\AiAssistant\Model;

use Magento\Backend\Model\Auth\Session;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Module\Manager;

class Access
{
    public function __construct(
        private readonly AuthorizationInterface $acl,
        private readonly ScopeConfigInterface $config,
        private readonly Manager $modules,
        private readonly Session $session
    ) {
    }

    public function flag(string $name): bool
    {
        return $this->config->isSetFlag('kramkit_assistant/general/' . $name);
    }

    public function allowed(string $action): bool
    {
        if (!$this->session->isLoggedIn() || !$this->session->getUser()->getIsActive()) {
            return false;
        }
        if (in_array($action, ['diagnostics', 'maintain', 'apply'], true)
            && $this->modules->isEnabled('Magento_AdminGws')
            && (int)$this->session->getUser()->getRole()->getData('gws_is_all') !== 1
        ) {
            return false;
        }
        return $this->flag('enabled')
            && $this->acl->isAllowed('KramKit_AiAssistant::use')
            && ($action !== 'chat' || $this->flag('ai'))
            && $this->acl->isAllowed('KramKit_AiAssistant::' . $action);
    }

    public function requirePermission(string $action): void
    {
        if (!$this->allowed($action)) {
            throw new LocalizedException(__('This Assistant action is unavailable for your role or installation.'));
        }
    }
}
