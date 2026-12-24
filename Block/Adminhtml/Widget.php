<?php
declare(strict_types=1);

namespace KramKit\AiAssistant\Block\Adminhtml;

use KramKit\AiAssistant\Model\Access;
use KramKit\AiAssistant\Model\PageContext;
use Magento\Backend\Block\Template;
use Magento\Backend\Block\Template\Context;

class Widget extends Template
{
    public function __construct(
        Context $context,
        private readonly PageContext $pages,
        private readonly Access $access,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    public function settings(): ?array
    {
        try {
            $page = $this->pages->capture($this->getLayout());
            if ($page === null) {
                return null;
            }
            $features = [];
            foreach (['chat', 'apply', 'support', 'sync', 'diagnostics', 'maintain'] as $action) {
                $features[$action] = $this->access->allowed($action);
            }
            return [
                'url' => $this->getUrl('kramkitassistant/assistant/run'),
                'token' => $page['token'],
                'module' => $page['module'] ?: 'Magento',
                'scope' => $page['scope'] === 'default' ? (string)__('All Store Views')
                    : ($page['scope'] === 'stores' ? (string)__('Store View %1', $page['scope_id'])
                        : (string)__('Website %1', $page['scope_id'])),
                'features' => $features,
                'notify' => $features['support'] && $this->access->flag('notifications'),
            ];
        } catch (\Throwable) {
            // An unavailable optional widget must never interrupt the host page.
            return null;
        }
    }
}
