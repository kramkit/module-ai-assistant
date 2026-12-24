<?php
declare(strict_types=1);

namespace KramKit\AiAssistant\Model\Source;

use Magento\Framework\Data\OptionSourceInterface;

class Format implements OptionSourceInterface
{
    public function toOptionArray(): array
    {
        return [
            ['value' => 'json_schema', 'label' => __('JSON schema')],
            ['value' => 'function', 'label' => __('Function call')],
        ];
    }
}
