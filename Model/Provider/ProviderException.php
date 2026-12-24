<?php
declare(strict_types=1);

namespace KramKit\AiAssistant\Model\Provider;

use Magento\Framework\Exception\LocalizedException;

class ProviderException extends LocalizedException
{
    public const DISABLED = 'disabled';
    public const SETTINGS = 'settings';
    public const KEY = 'key';
    public const MODE_CONFLICT = 'mode_conflict';
    public const ENDPOINT = 'endpoint';
    public const AUTHORIZATION = 'authorization';
    public const SCHEMA = 'schema';
    public const INVALID_RESPONSE = 'invalid_response';
    public const REQUEST_LIMIT = 'request_limit';
    public const QUOTA = 'quota';
    public const UNAVAILABLE = 'unavailable';
    public const COOLDOWN = 'cooldown';
    public const BUSY = 'busy';
    public const GUARD = 'guard';
    public const STALE_CONVERSATION = 'stale_conversation';
    public const SHARED_ACCESS = 'shared_access';
    public const SHARED_DENIED = 'shared_denied';
    public const SHARED_RATE_LIMIT = 'shared_rate_limit';
    public const SHARED_REPEAT = 'shared_repeat';
    public const SHARED_QUOTA = 'shared_quota';
    public const SHARED_UNAVAILABLE = 'shared_unavailable';
    public const SHARED_TIMEOUT = 'shared_timeout';
    public const SHARED_INCOMPLETE = 'shared_incomplete';

    public function __construct(
        public readonly string $reason,
        public readonly bool $retryBeforeSend = false,
        public readonly ?int $retryAfter = null
    ) {
        parent::__construct(match ($reason) {
            self::DISABLED => __('AI questions are disabled for this installation.'),
            self::SETTINGS => __('Configure the personal AI provider, model and structured output mode.'),
            self::KEY => __('Save a valid personal AI API key in Configuration.'),
            self::MODE_CONFLICT => __('Select personal AI access or clear the saved personal API key before using shared AI.'),
            self::ENDPOINT => __('Configure an AI endpoint with a public HTTPS address.'),
            self::AUTHORIZATION => __('The personal AI provider denied access. Check the API key, model permissions and regional availability.'),
            self::SCHEMA => __('The personal AI provider rejected the request. Check the model and its structured output support.'),
            self::INVALID_RESPONSE => __('The AI provider returned an incomplete or invalid structured response.'),
            self::REQUEST_LIMIT => __('The AI request limit was reached. Try again in a minute.'),
            self::QUOTA => __('The personal AI provider is rate limited or its quota was reached. Check the provider account before trying again.'),
            self::COOLDOWN => __('The AI provider is temporarily paused. Try again later.'),
            self::BUSY => __('An AI request is already running. Try again shortly.'),
            self::GUARD => __('The AI request controls are temporarily unavailable. Try again later.'),
            self::STALE_CONVERSATION => __('The AI connection changed. Submit the question again to start a new conversation.'),
            self::SHARED_ACCESS => __('Shared AI requires KramKit Core and a current connection. Open System > Tools > KramKit Connection to authorize this environment.'),
            self::SHARED_DENIED => __('Shared AI access was denied. Check your authorization or configure a personal API key under KramKit AI Assistant.'),
            self::SHARED_RATE_LIMIT => __('The shared AI gateway is rate limited. Try again later.'),
            self::SHARED_REPEAT => __('This request may already have been sent. Wait a minute before repeating it.'),
            self::SHARED_QUOTA => __('The shared AI allowance is exhausted. To continue now, select personal AI and configure your API key under KramKit AI Assistant.'),
            self::SHARED_TIMEOUT => __('The shared AI request timed out. No changes were made. Wait a minute before sending the same question again.'),
            self::SHARED_INCOMPLETE => __('The AI reply reached its length limit. No changes were made. Try asking about one setting at a time.'),
            self::SHARED_UNAVAILABLE => __('The shared AI gateway is temporarily unavailable. Try again later.'),
            default => __('The AI provider is temporarily unavailable. Try again later.')
        });
    }
}
