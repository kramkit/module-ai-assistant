<?php
declare(strict_types=1);

namespace KramKit\AiAssistant\Model;

use Magento\Backend\Model\Auth\Session;
use Magento\Framework\Exception\LocalizedException;

class Review
{
    public function __construct(private readonly Session $session)
    {
    }

    public function issue(string $kind, array $payload): string
    {
        $id = bin2hex(random_bytes(16));
        $this->session->setData('kramkit_review_' . $kind, [
            'id' => $id,
            'actor' => (int)$this->session->getUser()->getId(),
            'until' => time() + 600,
            'payload' => $payload,
        ]);
        return $id;
    }

    public function consume(string $kind, string $id): array
    {
        $review = $this->session->getData('kramkit_review_' . $kind, true);
        if (!$review || !hash_equals($review['id'], $id) || $review['until'] <= time()
            || $review['actor'] !== (int)$this->session->getUser()->getId()
        ) {
            throw new LocalizedException(__('Review the request again before confirming.'));
        }
        return $review['payload'];
    }
}
