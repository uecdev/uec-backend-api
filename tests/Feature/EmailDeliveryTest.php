<?php

namespace Tests\Feature;

use App\Enums\VerificationPurpose;
use App\Integrations\IntegrationRegistry;
use App\Integrations\WhatsApp\WhatsAppClient;
use App\Jobs\DeliverOtp;
use App\Livewire\Admin\System\Integrations;
use App\Models\EmailSuppression;
use App\Models\NotificationLog;
use App\Models\User;
use App\Models\WebhookEvent;
use App\Notifications\AccountNotice;
use App\Services\Auth\VerificationService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Symfony\Component\Mailer\Exception\TransportException;
use Tests\TestCase;

/** Resend (primary) → ZeptoMail (fallback) email delivery, and Resend delivery webhooks. */
class EmailDeliveryTest extends TestCase
{
    private const WEBHOOK_SECRET = 'whsec_dGVzdC1zaWduaW5nLXNlY3JldC1mb3ItcmVzZW5k';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'mail.default' => 'failover',
            'mail.mailers.failover.mailers' => ['resend', 'zeptomail'],
            'mail.from.address' => 'no-reply@uec.org.ng',
            'mail.from.name' => 'United Evangelical Church',
            'services.resend.key' => 're_test_key',
            'services.resend.webhook_secret' => self::WEBHOOK_SECRET,
            'services.zeptomail.token' => 'zepto-key',
            'services.zeptomail.host' => 'api.zeptomail.com',
        ]);
    }

    private function sendWelcome(string $to = 'member@example.com'): void
    {
        Notification::route('mail', $to)->notifyNow(new AccountNotice(AccountNotice::WELCOME, 'Grace'));
    }

    private function postResend(array $payload, ?string $svixId = null, ?int $timestamp = null, ?string $secret = null): TestResponse
    {
        $body = json_encode($payload);
        $svixId ??= 'msg_'.bin2hex(random_bytes(6));
        $timestamp ??= now()->getTimestamp();
        $key = base64_decode(substr($secret ?? self::WEBHOOK_SECRET, 6));
        $signature = 'v1,'.base64_encode(hash_hmac('sha256', "{$svixId}.{$timestamp}.{$body}", $key, true));

        return $this->call('POST', '/api/v1/webhooks/resend', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_SVIX_ID' => $svixId,
            'HTTP_SVIX_TIMESTAMP' => (string) $timestamp,
            'HTTP_SVIX_SIGNATURE' => 'v1,bm90LXRoaXMtb25l '.$signature, // several signatures may be listed
        ], $body);
    }

    private function event(string $type, string $emailId, array $data = []): array
    {
        return ['type' => $type, 'created_at' => now()->toIso8601String(), 'data' => array_merge([
            'email_id' => $emailId, 'from' => 'United Evangelical Church <no-reply@uec.org.ng>', 'to' => ['member@example.com'], 'subject' => 'Welcome',
        ], $data)];
    }

    private function sentLog(string $emailId, string $to = 'me•••@example.com'): NotificationLog
    {
        return NotificationLog::query()->create([
            'channel' => 'mail', 'type' => 'welcome', 'destination' => $to, 'status' => 'sent',
            'provider' => 'resend', 'provider_message_id' => $emailId,
        ]);
    }

    public function test_resend_is_the_primary_provider_and_its_email_id_is_logged(): void
    {
        Http::fake(['api.resend.com/emails' => Http::response(['id' => '4ef9a417-02e9-4d39-ad75-9611e0fcc33c'])]);

        $this->sendWelcome();

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $r) => $r->url() === 'https://api.resend.com/emails'
            && $r->hasHeader('Authorization', 'Bearer re_test_key')
            && $r->hasHeader('Idempotency-Key')
            && $r['from'] === 'United Evangelical Church <no-reply@uec.org.ng>'
            && $r['to'] === ['member@example.com']
            && is_string($r['html']) && $r['subject'] !== '');
        $log = NotificationLog::query()->sole();
        $this->assertSame(['mail', 'sent', 'resend', '4ef9a417-02e9-4d39-ad75-9611e0fcc33c'], [$log->channel, $log->status, $log->provider, $log->provider_message_id]);
        $this->assertDatabaseHas('integration_logs', ['integration' => 'resend', 'success' => true]);
    }

    public function test_zeptomail_takes_over_when_resend_rejects_the_email(): void
    {
        Http::fake([
            'api.resend.com/emails' => Http::response(['statusCode' => 401, 'name' => 'validation_error', 'message' => 'API key is invalid'], 401),
            'api.zeptomail.com/v1.1/email' => Http::response(['request_id' => 'zepto-req-1', 'message' => 'OK'], 201),
        ]);

        $this->sendWelcome();

        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'api.zeptomail.com') && $r['to'][0]['email_address']['address'] === 'member@example.com');
        $log = NotificationLog::query()->sole();
        $this->assertSame(['sent', 'zeptomail', 'zepto-req-1'], [$log->status, $log->provider, $log->provider_message_id]);
        $this->assertDatabaseHas('integration_logs', ['integration' => 'resend', 'success' => false, 'error' => 'API key is invalid']);
    }

    public function test_an_unconfigured_resend_falls_back_without_calling_it(): void
    {
        config(['services.resend.key' => '']);
        Http::fake(['api.zeptomail.com/v1.1/email' => Http::response(['request_id' => 'zepto-req-2'], 201)]);

        $this->sendWelcome();

        Http::assertSentCount(1);
        $this->assertSame('zeptomail', NotificationLog::query()->sole()->provider);
    }

    public function test_an_email_otp_fails_loudly_when_every_provider_fails(): void
    {
        Http::fake([
            'api.resend.com/emails' => Http::response(['message' => 'Daily quota exceeded'], 429),
            'api.zeptomail.com/v1.1/email' => Http::response(['error' => ['message' => 'Invalid token']], 401),
        ]);

        try {
            (new DeliverOtp('email', 'praise@example.com', '123456', 'register'))->handle(app(WhatsAppClient::class));
            $this->fail('Expected the delivery to fail.');
        } catch (TransportException) {
            // DeliverOtp re-throws so the queue retries it.
        }

        $log = NotificationLog::query()->sole();
        $this->assertSame(['failed', 'otp.register'], [$log->status, $log->type]);
    }

    public function test_signed_delivery_event_updates_the_log_once(): void
    {
        $log = $this->sentLog('em_1');
        $payload = $this->event('email.delivered', 'em_1');

        $this->postResend($payload, 'msg_1')->assertOk()->assertJson(['status' => 'queued']);
        $this->postResend($payload, 'msg_1')->assertOk()->assertJson(['status' => 'duplicate']);

        $this->assertSame('delivered', $log->fresh()->delivery_status);
        $this->assertNotNull($log->fresh()->delivery_updated_at);
        $event = WebhookEvent::query()->sole();
        $this->assertSame(['resend', 'email.delivered', 'em_1', 'processed'], [$event->provider, $event->type, $event->reference, $event->status]);
    }

    public function test_invalid_expired_or_unconfigured_signatures_are_rejected(): void
    {
        $payload = $this->event('email.delivered', 'em_2');

        $this->postResend($payload, secret: 'whsec_'.base64_encode('a-different-secret'))->assertStatus(401)->assertJson(['status' => 'invalid_signature']);
        $this->postResend($payload, timestamp: now()->subMinutes(10)->getTimestamp())->assertStatus(401);
        $this->assertDatabaseHas('audit_logs', ['action' => 'security.webhook_signature_invalid']);

        config(['services.resend.webhook_secret' => '']);
        $this->postResend($payload)->assertStatus(503)->assertJson(['status' => 'not_configured']);

        $this->assertSame(0, WebhookEvent::query()->count());
    }

    public function test_a_permanent_bounce_suppresses_the_address_for_later_notices(): void
    {
        $user = $this->member(['email' => 'gone@example.com']);
        $log = $this->sentLog('em_3', 'go•••@example.com');

        $this->postResend($this->event('email.bounced', 'em_3', [
            'to' => ['Grace <gone@example.com>'],
            'bounce' => ['type' => 'Permanent', 'subType' => 'General', 'message' => 'Mailbox does not exist'],
        ]))->assertOk();

        $this->assertSame('bounced', $log->fresh()->delivery_status);
        $this->assertSame('Permanent bounce: Mailbox does not exist', $log->fresh()->error);
        $this->assertDatabaseHas('email_suppressions', ['email' => 'gone@example.com', 'reason' => 'bounced', 'provider' => 'resend']);
        $this->assertNotContains('mail', (new AccountNotice(AccountNotice::PASSWORD_CHANGED))->via($user));

        // A late "delivered" never overwrites the bounce.
        $this->postResend($this->event('email.delivered', 'em_3'))->assertOk();
        $this->assertSame('bounced', $log->fresh()->delivery_status);
    }

    public function test_a_transient_bounce_does_not_suppress_but_a_complaint_does(): void
    {
        $this->postResend($this->event('email.bounced', 'em_4', ['bounce' => ['type' => 'Transient', 'message' => 'Mailbox full']]))->assertOk();
        $this->assertFalse(EmailSuppression::isSuppressed('member@example.com'));

        $this->postResend($this->event('email.complained', 'em_5'))->assertOk();
        $this->assertTrue(EmailSuppression::isSuppressed('Member@Example.com'));
    }

    public function test_unhandled_event_types_are_recorded_and_ignored(): void
    {
        $this->postResend($this->event('email.opened', 'em_6'))->assertOk();

        $this->assertSame('ignored', WebhookEvent::query()->sole()->status);
    }

    public function test_verifying_an_email_otp_lifts_the_suppression(): void
    {
        EmailSuppression::suppress('gone@example.com', 'bounced', 'resend');
        Queue::fake([DeliverOtp::class]);
        $service = app(VerificationService::class);

        $challenge = $service->start(VerificationPurpose::Register, 'email', 'gone@example.com', draft: ['name' => 'Grace']);
        $service->verify($challenge['verification_id'], $this->capturedOtp(), [VerificationPurpose::Register]);

        $this->assertFalse(EmailSuppression::isSuppressed('gone@example.com'));
    }

    public function test_admin_can_test_each_email_provider_on_its_own(): void
    {
        Http::fake([
            'api.resend.com/emails' => Http::response(['id' => 'em_test']),
            'api.zeptomail.com/v1.1/email' => Http::response(['request_id' => 'zepto-test'], 201),
        ]);
        $this->actingAs(User::factory()->withRole('super_admin')->create());

        $registry = app(IntegrationRegistry::class)->all();
        $this->assertTrue($registry['resend']['configured']);
        $this->assertTrue($registry['zeptomail']['configured']);

        Livewire::test(Integrations::class)->set('testEmail', 'ops@uec.org.ng')->call('test', 'zeptomail')
            ->assertSet('results.zeptomail.ok', true);

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'api.zeptomail.com') && $r['subject'] === 'UEC Zoho ZeptoMail test');
        $this->assertDatabaseHas('audit_logs', ['action' => 'integration.tested']);
    }
}
