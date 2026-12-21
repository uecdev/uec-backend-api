<?php

namespace App\Services\Notifications;

use App\Models\EmailSuppression;
use App\Models\NotificationLog;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Applies a Resend delivery event:
 *  - updates the delivery status of the matching notification_logs row (by Resend email id);
 *  - suppresses addresses that permanently bounced, complained or that Resend suppressed,
 *    so later notices are not sent to them (EmailSuppression).
 * Events arrive out of order, so a status never moves to a lower rank (e.g. delivered never
 * overwrites bounced). Opens/clicks are ignored: tracking is off.
 */
class EmailDeliveryWebhookHandler
{
    private const STATUS = [
        'email.delivery_delayed' => 'delayed',
        'email.delivered' => 'delivered',
        'email.bounced' => 'bounced',
        'email.complained' => 'complained',
        'email.failed' => 'failed',
        'email.suppressed' => 'suppressed',
    ];

    private const RANK = ['delayed' => 1, 'delivered' => 2, 'bounced' => 3, 'complained' => 3, 'failed' => 3, 'suppressed' => 3];

    /** @return string processed | ignored */
    public function handle(array $payload): string
    {
        $status = self::STATUS[$payload['type'] ?? ''] ?? null;
        $data = is_array($payload['data'] ?? null) ? $payload['data'] : [];
        if ($status === null) {
            return 'ignored';
        }

        $detail = $this->detail($status, $data);

        if (is_string($emailId = $data['email_id'] ?? null) && $emailId !== '') {
            $this->updateLogs($emailId, $status, $detail, $this->occurredAt($payload));
        }

        if ($reason = $this->suppressionReason($status, $data)) {
            foreach ((array) ($data['to'] ?? []) as $recipient) {
                if (is_string($recipient) && ($address = $this->address($recipient))) {
                    EmailSuppression::suppress($address, $reason, 'resend', $detail);
                }
            }
        }

        return 'processed';
    }

    private function updateLogs(string $emailId, string $status, ?string $detail, Carbon $at): void
    {
        NotificationLog::query()
            ->where('channel', 'mail')
            ->where('provider_message_id', $emailId)
            ->get()
            ->each(function (NotificationLog $log) use ($status, $detail, $at) {
                if (self::RANK[$status] < (self::RANK[$log->delivery_status] ?? 0)) {
                    return;
                }
                $log->forceFill(array_filter([
                    'delivery_status' => $status,
                    'delivery_updated_at' => $at,
                    'error' => $detail !== null ? mb_substr($detail, 0, 500) : null,
                ], fn ($v) => $v !== null))->save();
            });
    }

    /** Only permanent outcomes suppress: a transient (soft) bounce may succeed next time. */
    private function suppressionReason(string $status, array $data): ?string
    {
        return match ($status) {
            'bounced' => strcasecmp((string) ($data['bounce']['type'] ?? ''), 'Permanent') === 0 ? 'bounced' : null,
            'complained' => 'complained',
            'suppressed' => 'suppressed',
            default => null,
        };
    }

    private function detail(string $status, array $data): ?string
    {
        $message = match ($status) {
            'bounced' => trim(($data['bounce']['type'] ?? '').' bounce: '.($data['bounce']['message'] ?? $data['bounce']['subType'] ?? '')),
            'failed' => $data['failed']['reason'] ?? 'Delivery failed',
            'complained' => 'Recipient reported the email as spam',
            'suppressed' => $data['suppressed']['message'] ?? 'Recipient is on the provider suppression list',
            default => null,
        };

        return is_string($message) && $message !== '' ? $message : null;
    }

    /** Accepts "addr@example.com" or "Name <addr@example.com>". */
    private function address(string $recipient): ?string
    {
        $value = preg_match('/<([^>]+)>/', $recipient, $m) ? $m[1] : $recipient;
        $value = trim($value);

        return filter_var($value, FILTER_VALIDATE_EMAIL) ? $value : null;
    }

    private function occurredAt(array $payload): Carbon
    {
        try {
            return isset($payload['created_at']) && is_string($payload['created_at']) ? Carbon::parse($payload['created_at']) : now();
        } catch (Throwable) {
            return now();
        }
    }
}
