<?php

declare(strict_types=1);

namespace Modules\Webhooks;

use Core\Jobs\JobContext;
use RuntimeException;

/**
 * Durable JobQueue handler for outbound webhook deliveries with automatic exponential backoff
 * retries and dead-letter tracking on persistent endpoint failure.
 */
final class WebhookDeliveryJob
{
    public const string TYPE = 'webhook_deliver';

    public function __construct(
        private readonly WebhookDispatcher $dispatcher,
    ) {}

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function __invoke(array $payload, JobContext $ctx): array
    {
        $event = (string) ($payload['event'] ?? '');
        $endpointId = (string) ($payload['endpoint_id'] ?? '');
        $data = is_array($payload['data'] ?? null) ? $payload['data'] : [];

        $result = $this->dispatcher->deliverQueued($event, $data, $endpointId);
        if (empty($result['ok'])) {
            throw new RuntimeException((string) ($result['error'] ?? 'Webhook teslimatı başarısız oldu.'));
        }

        return $result;
    }
}
