<?php
declare(strict_types=1);

namespace KramKit\AiAssistant\Model;

use JsonSchema\Validator;
use Magento\Framework\Exception\LocalizedException;

class Proposal
{
    public function schema(array $capabilities): array
    {
        $fields = [];
        foreach ((array)($capabilities['schema']['properties'] ?? []) as $field => $property) {
            $state = $capabilities['current'][$field] ?? [];
            if ($property['type'] === 'boolean' && ($state['writable'] ?? false) === true
                && is_bool($state['value'] ?? null)
            ) {
                $fields[] = $field;
            }
        }
        $properties = [
            'decision' => ['type' => 'string', 'enum' => $fields ? ['answer', 'clarify', 'propose'] : ['answer', 'clarify']],
            'answer' => ['type' => 'string'],
        ];
        if ($fields) {
            $properties['changes'] = [
                'type' => 'array',
                'items' => [
                    'type' => 'object',
                    'properties' => [
                        'field' => ['type' => 'string', 'enum' => $fields],
                        'value' => ['type' => 'boolean'],
                    ],
                    'additionalProperties' => false,
                    'required' => ['field', 'value'],
                ],
            ];
        }
        return [
            'type' => 'object',
            'properties' => $properties,
            'additionalProperties' => false,
            'required' => array_keys($properties),
        ];
    }

    public function parse(string $raw, array $schema): array
    {
        $invalid = new LocalizedException(__('The AI response did not match the permitted format. No changes were made.'));
        $result = json_decode($raw, false, 12);
        if (!is_object($result)) {
            throw $invalid;
        }
        $validator = new Validator();
        $validator->validate($result, json_decode(json_encode($schema, JSON_THROW_ON_ERROR)));
        if (!$validator->isValid() || trim($result->answer) === '' || mb_strlen($result->answer) > 4000) {
            throw $invalid;
        }
        $changes = [];
        foreach ($result->changes ?? [] as $change) {
            if (isset($changes[$change->field])) {
                throw $invalid;
            }
            $changes[$change->field] = $change->value;
        }
        $decision = $result->decision;
        $answer = trim($result->answer);
        // A question and a change list must never produce a confirmation button together.
        $question = preg_match('/[?？؟]/u', $answer) === 1;
        if ($decision === 'clarify' || ($decision === 'propose' && $question)) {
            if (!$question) {
                // Keep a useful limitation or reason, even when the model omitted the question.
                $prompt = isset($schema['properties']['changes'])
                    ? (string)__('What would you like to do with the available settings?')
                    : (string)__('Which part would you like me to explain?');
                $answer = $changes === [] ? $answer . "\n\n" . $prompt : $prompt;
            }
            return ['decision' => 'clarify', 'answer' => $answer, 'changes' => []];
        }
        if (($decision === 'propose') !== ($changes !== [])) {
            throw $invalid;
        }
        return ['decision' => $decision, 'answer' => $answer, 'changes' => $changes];
    }
}
