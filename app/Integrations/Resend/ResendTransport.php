<?php

namespace App\Integrations\Resend;

use App\Integrations\IntegrationException;
use App\Integrations\Mail\HttpMailTransport;
use Illuminate\Support\Str;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Part\DataPart;

/**
 * Laravel mail transport for the Resend HTTP API (POST /emails). Registered as the
 * "resend" mailer and used first by the "failover" mailer (Resend → ZeptoMail).
 * Delivery outcomes arrive later through the signed webhook (webhooks/resend).
 */
class ResendTransport extends HttpMailTransport
{
    public function __construct(private readonly string $apiKey, private readonly string $baseUrl = 'https://api.resend.com')
    {
        parent::__construct();
    }

    protected function integrationName(): string
    {
        return 'resend';
    }

    protected function deliver(Email $email): ?string
    {
        if ($this->apiKey === '') {
            throw IntegrationException::notConfigured('resend');
        }

        $from = $email->getFrom()[0] ?? null;
        $payload = array_filter([
            'from' => $from ? $this->format($from) : null,
            'to' => array_map($this->format(...), $email->getTo()),
            'cc' => array_map($this->format(...), $email->getCc()) ?: null,
            'bcc' => array_map($this->format(...), $email->getBcc()) ?: null,
            'reply_to' => array_map($this->format(...), $email->getReplyTo()) ?: null,
            'subject' => (string) $email->getSubject(),
            'html' => $email->getHtmlBody(),
            'text' => $email->getTextBody(),
            'attachments' => array_map(fn (DataPart $part) => [
                'filename' => $part->getFilename() ?? 'attachment',
                'content' => base64_encode($part->getBody()),
                'content_type' => $part->getMediaType().'/'.$part->getMediaSubtype(),
            ], $email->getAttachments()) ?: null,
        ], fn ($v) => $v !== null);

        // The key makes the client's own retry (timeouts, 5xx) safe: Resend sends at most once per key.
        $response = $this->call('email.send', 'POST', '/emails', fn () => $this->http((int) config('services.resend.timeout', 15), 2)
            ->withToken($this->apiKey)
            ->withHeaders(['Idempotency-Key' => (string) Str::uuid()])
            ->post(rtrim($this->baseUrl, '/').'/emails', $payload));

        if (! $response->successful()) {
            throw new IntegrationException('resend', (string) ($response->json('message') ?? 'Email rejected.'), $response->status());
        }

        return is_string($id = $response->json('id')) ? $id : null;
    }

    /** "Name <address>", with characters that would break the format removed from the name. */
    private function format(Address $address): string
    {
        $name = trim(str_replace(['"', '<', '>', ',', ';', "\r", "\n"], '', $address->getName()));

        return $name === '' ? $address->getAddress() : "{$name} <{$address->getAddress()}>";
    }
}
