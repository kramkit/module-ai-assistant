<?php
declare(strict_types=1);

namespace KramKit\AiAssistant\Model\Source;

use Magento\Framework\Data\OptionSourceInterface;

class Mode implements OptionSourceInterface
{
    public function toOptionArray(): array
    {
        return [
            ['value' => 'shared', 'label' => __('KramKit gateway with installation consent')],
            ['value' => 'personal', 'label' => __('Personal API only')],
        ];
    }
}
