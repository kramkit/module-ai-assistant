<?php
declare(strict_types=1);

namespace KramKit\AiAssistant\Controller\Adminhtml\Assistant;

use KramKit\AiAssistant\Model\Workspace;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Data\Form\FormKey\Validator;
use Magento\Framework\Exception\LocalizedException;
use Psr\Log\LoggerInterface;

class Run extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_AiAssistant::use';

    public function __construct(
        Context $context,
        private readonly JsonFactory $json,
        private readonly Validator $validator,
        private readonly Workspace $workspace,
        private readonly LoggerInterface $logger
    ) {
        parent::__construct($context);
    }

    public function execute(): Json
    {
        $result = $this->json->create();
        $result->setHeader('Cache-Control', 'no-store, private', true);
        $request = $this->getRequest();
        if (!$request->isPost() || !$this->validator->validate($request)) {
            return $result->setHttpResponseCode(403)->setData(['error' => (string)__('Reload this Admin page.')]);
        }
        try {
            $input = $request->getPostValue('payload');
            if (!is_string($input) || strlen($input) > 16384) {
                throw new LocalizedException(__('The Assistant request is too large or missing.'));
            }
            $data = json_decode($input, true, 8);
            if (!is_array($data) || !is_string($data['token'] ?? null) || !is_string($data['action'] ?? null)) {
                throw new LocalizedException(__('Invalid Assistant request.'));
            }
            $adminLocale = $data['action'] === 'ask' ? $this->_localeResolver->getLocale() : null;
            return $result->setData([
                'data' => $this->workspace->run($data['token'], $data['action'], $data, $adminLocale),
            ]);
        } catch (LocalizedException $error) {
            return $result->setData(['error' => $error->getMessage()]);
        } catch (\Throwable $error) {
            $this->logger->warning('KramKit Assistant request failed.', ['type' => $error::class]);
            return $result->setData(['error' => (string)__('Request interrupted. Check the current state before retrying.')]);
        }
    }
}
