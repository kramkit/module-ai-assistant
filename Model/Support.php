<?php
declare(strict_types=1);

namespace KramKit\AiAssistant\Model;

use KramKit\AiAssistant\Api\CentralInterface;
use Magento\Backend\Model\Auth\Session;
use Magento\Framework\App\ProductMetadataInterface;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\Exception\LocalizedException;

class Support
{
    private const PROBLEM_TYPES = ['support', 'bug_report', 'configuration_help', 'magento_diagnostics'];

    public function __construct(
        private readonly CentralInterface $central,
        private readonly Review $review,
        private readonly SafeText $safe,
        private readonly Session $session,
        private readonly EncryptorInterface $encryptor,
        private readonly ProductMetadataInterface $platform,
        private readonly Knowledge $knowledge,
        private readonly TicketDiagnostics $diagnostics
    ) {
    }

    public static function types(): array
    {
        return [
            'support' => __('Support'),
            'bug_report' => __('Bug report'),
            'feature_request' => __('Feature request'),
            'configuration_help' => __('Configuration help'),
            'custom_development' => __('Custom development'),
            'magento_diagnostics' => __('Magento diagnostics'),
            'service_request' => __('Service request'),
        ];
    }

    public function preview(array $page, array $data): array
    {
        $payload = ['body' => $this->safe->input($data['body'] ?? null)];
        $items = [];
        if (!empty($data['id'])) {
            $payload['id'] = $this->ticketId($data['id']);
        } else {
            $type = $data['type'] ?? null;
            if (!is_string($type) || !isset(self::types()[$type])) {
                throw new LocalizedException(__('Select a ticket type.'));
            }
            $payload['type'] = $type;
            $payload['subject'] = $this->safe->input($data['subject'] ?? null, 120);
            $installed = $this->central->inventory();
            $problem = in_array($type, self::PROBLEM_TYPES, true);
            $module = $page['module'];
            if (array_key_exists('support_module', $data)) {
                $module = $data['support_module'];
                if (!is_string($module) || ($module !== '' && !array_key_exists($module, $installed))) {
                    throw new LocalizedException(__('Select an enabled KramKit module or Magento.'));
                }
            }
            $payload['context'] = array_filter([
                'module' => $module,
                'version' => TicketDiagnostics::release($installed[$module] ?? null),
                'magento' => TicketDiagnostics::release($this->platform->getVersion()),
            ]);
            if ($problem) {
                foreach (['steps' => 1200, 'expected' => 800] as $key => $limit) {
                    $value = $data[$key] ?? '';
                    if (!is_string($value) || trim($value) !== '') {
                        $payload[$key] = $this->safe->input($value, $limit);
                    }
                }
                if (($data['include_diagnostics'] ?? false) === true) {
                    $payload['context']['diagnostics'] = $this->diagnostics->capture(['module' => $module] + $page, $installed);
                }
            }
            if ($type === 'feature_request') {
                if (($data['share_need'] ?? false) === true) {
                    if (!array_key_exists($module, $installed)) {
                        throw new LocalizedException(__('Select an installed product before sharing a feature request count.'));
                    }
                    $payload['share_need'] = true;
                }
                $items = $this->knowledge->search($payload['subject'], $module, $installed);
            }
        }
        return [
            'preview' => $payload,
            'review' => $this->review->issue('ticket', $payload),
            'items' => $items,
        ];
    }

    public function run(string $action, string $id): array
    {
        $actor = $this->encryptor->hash('kramkit-support:' . (int)$this->session->getUser()->getId());
        $payload = ['actor' => $actor];
        if ($action === 'send') {
            $payload += $this->review->consume('ticket', $id);
            if (isset($payload['context']['diagnostics']) || isset($payload['steps']) || isset($payload['expected'])) {
                // Older transports discard fields they do not recognize.
                if (!method_exists($this->central, 'supportsTicketDiagnostics')
                    || !$this->central->supportsTicketDiagnostics()
                ) {
                    throw new LocalizedException(__('Update KramKit Core before sending a detailed problem report.'));
                }
                $this->diagnostics->checkAccess($payload['context']);
            }
            $payload['request_id'] = $id;
            $operation = isset($payload['id']) ? 'ticket.reply' : 'ticket.create';
        } elseif ($action === 'read') {
            $operation = 'ticket.read';
            $payload['id'] = $this->ticketId($id);
        } else {
            $operation = $action === 'unread' ? 'notifications' : 'ticket.list';
        }
        $response = $this->central->request($operation, $payload);
        if ($response['status'] !== 'ok') {
            throw new LocalizedException(
                $action === 'send'
                    ? __('Delivery was not confirmed. Check your tickets before resubmitting.')
                    : __('Support is unavailable. Check the KramKit connection and support consent.')
            );
        }
        $result = $response['data'];
        if ($action === 'unread') {
            return ['unread' => count(array_filter($result['notifications'], static fn ($row) => $row['unread']))];
        }
        if (isset($result['url'])) {
            $result['url'] = $this->safe->link($result['url']);
        }
        return $result;
    }

    private function ticketId(mixed $id): string
    {
        if (!is_string($id) || !preg_match('/^[a-zA-Z0-9_-]{1,128}$/D', $id)) {
            throw new LocalizedException(__('Select a ticket.'));
        }
        return $id;
    }
}
