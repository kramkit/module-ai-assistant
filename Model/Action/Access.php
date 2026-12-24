<?php
declare(strict_types=1);

namespace KramKit\AiAssistant\Model\Action;

use KramKit\AiAssistant\Model\Access as AssistantAccess;
use Magento\Backend\Model\Auth\Session;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Exception\AuthorizationException;
use Magento\User\Model\User;

class Access
{
    public function __construct(
        private readonly Session $session,
        private readonly AuthorizationInterface $authorization,
        private readonly AssistantAccess $assistantAccess,
    ) {
    }

    public function adminId(): int
    {
        $user = $this->session->getUser();
        if (!$user instanceof User
            || (int) $user->getId() <= 0
            || (int) $user->getIsActive() !== 1
            || !$this->assistantAccess->allowed('apply')
            || !$this->authorization->isAllowed('Magento_Config::config')
        ) {
            throw new AuthorizationException(__('You are not authorized to configure modules with the Assistant.'));
        }

        return (int) $user->getId();
    }

    public function requireModuleAccess(string $resource): void
    {
        if (!$this->authorization->isAllowed($resource)) {
            throw new AuthorizationException(__('You are not authorized to configure this module.'));
        }
    }
}
