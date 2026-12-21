<?php

namespace App\Services\Notifications;

use App\Integrations\Resend\ResendWebhookSignature;
use App\Jobs\ProcessWebhookEvent;
use App\Models\WebhookEvent;
use App\Services\Audit\AuditLogger;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Verifies, de-duplicates (by svix-id) and queues Resend delivery webhooks.
 * Processing happens on the "webhooks" queue (EmailDeliveryWebhookHandler).
 */
class EmailWebhookIngestor
{
    public function __construct(private readonly AuditLogger $audit) {}

    /** @return array{0: int, 1: string} [http status, outcome] */
    public function ingest(Request $request): array
    {
        $secret = (string) config('services.resend.webhook_secret');
        if ($secret === '') {
            return [503, 'not_configured'];
        }

        $id = $request->header('svix-id');
        $body = $request->getContent();

        if (! ResendWebhookSignature::verify($secret, $id, $request->header('svix-timestamp'), $request->header('svix-signature'), $body)) {
            $this->audit->security('webhook_signature_invalid', 'Rejected resend webhook with an invalid or expired signature.', [
                'provider' => 'resend', 'ip' => $request->ip(),
            ]);

            return [401, 'invalid_signature'];
        }

        $payload = json_decode($body, true);
        if (! is_array($payload)) {
            return [400, 'invalid_payload'];
        }

        $eventId = strtolower((string) Str::ulid());
        $emailId = $payload['data']['email_id'] ?? null;

        // Resend retries with the same svix-id, so it is the idempotency key.
        $inserted = WebhookEvent::query()->insertOrIgnore([
            'id' => $eventId,
            'provider' => 'resend',
            'event_key' => mb_substr((string) $id, 0, 191),
            'type' => mb_substr((string) ($payload['type'] ?? 'unknown'), 0, 80),
            'reference' => is_string($emailId) ? mb_substr($emailId, 0, 100) : null,
            'payload' => json_encode($payload),
            'status' => 'received',
            'attempts' => 0,
            'ip' => $request->ip(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        if ($inserted === 0) {
            return [200, 'duplicate'];
        }

        ProcessWebhookEvent::dispatch($eventId)->onQueue('webhooks');

        return [200, 'queued'];
    }
}
