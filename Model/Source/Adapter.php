<?php
declare(strict_types=1);

namespace KramKit\AiAssistant\Model\Source;

use Magento\Framework\Data\OptionSourceInterface;

class Adapter implements OptionSourceInterface
{
    public function toOptionArray(): array
    {
        return [
            ['value' => 'groq', 'label' => __('Groq')],
            ['value' => 'cloudflare', 'label' => __('Cloudflare Workers AI')],
            ['value' => 'openrouter', 'label' => __('OpenRouter')],
            ['value' => 'gemini', 'label' => __('Google Gemini')],
            ['value' => 'openai', 'label' => __('OpenAI')],
            ['value' => 'anthropic', 'label' => __('Anthropic')],
            ['value' => 'compatible', 'label' => __('Other OpenAI-compatible API')],
        ];
    }
}
