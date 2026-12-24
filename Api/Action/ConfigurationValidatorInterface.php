<?php
declare(strict_types=1);

namespace KramKit\AiAssistant\Api\Action;

/**
 * Validates a candidate state using the current and proposed values for registered fields.
 *
 * @api
 */
interface ConfigurationValidatorInterface
{
    /**
     * @throws \Magento\Framework\Exception\LocalizedException
     */
    public function validate(array $current, array $proposed, string $scope, int $scopeId): void;
}
