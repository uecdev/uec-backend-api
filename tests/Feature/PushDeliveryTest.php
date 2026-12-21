<?php

namespace Tests\Feature;

use App\Integrations\Firebase\FcmClient;
use App\Livewire\Admin\System\Integrations;
use App\Models\Device;
use App\Models\Subscription;
use App\Models\User;
use App\Notifications\SubscriptionNotification;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Sleep;
use Livewire\Livewire;
use Tests\TestCase;

/** Firebase push: device registration → FCM HTTP v1 → retries, token pruning and the admin test push. */
class PushDeliveryTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->configureFirebase();
        Sleep::fake();
    }

    private function fcmError(int $status, string $code, array $extra = []): array
    {
        return ['error' => ['code' => $status, 'status' => $code, 'message' => $extra['message'] ?? 'error', 'details' => $extra['details'] ?? []]];
    }

    public function test_registered_device_receives_a_transactional_push_end_to_end(): void
    {
        Mail::fake();
        Http::fake([
            'oauth2.googleapis.com/token' => Http::response(['access_token' => 'ya29.test', 'expires_in' => 3600]),
            'fcm.googleapis.com/*' => Http::response(['name' => 'projects/uec-test/messages/1']),
        ]);
        config(['services.firebase.android_channel_id' => 'uec_default']);
        $user = $this->member(['email' => 'member@example.com']);

        $this->postJson('/api/v1/me/devices', ['token' => 'fcm-phone-1', 'platform' => 'android', 'app_version' => '1.2.0', 'locale' => 'en'], $this->tokenFor($user))
            ->assertNoContent();
        $user->notifyNow(new SubscriptionNotification(Subscription::factory()->create(['user_id' => $user->id]), 'expired'));

        Http::assertSent(fn (Request $r) => $r->url() === 'https://fcm.googleapis.com/v1/projects/uec-test/messages:send'
            && $r->hasHeader('Authorization', 'Bearer ya29.test')
            && $r['message']['token'] === 'fcm-phone-1'
            && $r['message']['data'] === ['route' => '/subscription', 'type' => 'subscription_expired']
            && $r['message']['android']['notification']['channel_id'] === 'uec_default'
            && $r['message']['apns']['payload']['aps']['sound'] === 'default');
        $this->assertDatabaseHas('notification_logs', ['user_id' => $user->id, 'channel' => 'fcm', 'status' => 'sent', 'destination' => 'devices']);
    }

    public function test_a_bad_payload_is_never_mistaken_for_dead_tokens(): void
    {
        Http::fake([
            'oauth2.googleapis.com/token' => Http::response(['access_token' => 'ya29.test']),
            'fcm.googleapis.com/*' => fn (Request $r) => match ($r['message']['token']) {
                // Payload problem (e.g. data too large): the token is fine.
                'payload-bug' => Http::response($this->fcmError(400, 'INVALID_ARGUMENT', ['message' => 'Request contains an invalid argument.',
                    'details' => [['@type' => 'type.googleapis.com/google.rpc.BadRequest', 'fieldViolations' => [['field' => 'message.data']]]]]), 400),
                // Malformed token: FCM names the token field.
                'garbage-token' => Http::response($this->fcmError(400, 'INVALID_ARGUMENT', ['message' => 'The registration token is not a valid FCM registration token',
                    'details' => [['@type' => 'type.googleapis.com/google.firebase.fcm.v1.FcmError', 'errorCode' => 'INVALID_ARGUMENT']]]), 400),
                'uninstalled' => Http::response($this->fcmError(404, 'NOT_FOUND', ['details' => [['errorCode' => 'UNREGISTERED']]]), 404),
                'apns-key-missing' => Http::response($this->fcmError(401, 'UNAUTHENTICATED', ['details' => [['errorCode' => 'THIRD_PARTY_AUTH_ERROR']]]), 401),
            },
        ]);

        $results = app(FcmClient::class)->sendMany(['payload-bug', 'garbage-token', 'uninstalled', 'apns-key-missing'], 'T', 'B');

        $this->assertSame([
            'payload-bug' => FcmClient::RESULT_ERROR,
            'garbage-token' => FcmClient::RESULT_INVALID_TOKEN,
            'uninstalled' => FcmClient::RESULT_INVALID_TOKEN,
            'apns-key-missing' => FcmClient::RESULT_ERROR,
        ], $results);
    }

    public function test_an_expired_access_token_is_refreshed_and_the_send_retried(): void
    {
        Http::fake([
            'oauth2.googleapis.com/token' => Http::sequence()
                ->push(['access_token' => 'ya29.revoked'])
                ->push(['access_token' => 'ya29.fresh']),
            'fcm.googleapis.com/*' => fn (Request $r) => $r->hasHeader('Authorization', 'Bearer ya29.fresh')
                ? Http::response(['name' => 'projects/uec-test/messages/2'])
                : Http::response($this->fcmError(401, 'UNAUTHENTICATED'), 401),
        ]);

        $this->assertSame(['t1' => FcmClient::RESULT_OK], app(FcmClient::class)->sendMany(['t1'], 'T', 'B'));
        Http::assertSentCount(4); // token, 401, fresh token, success
    }

    public function test_throttled_sends_wait_for_retry_after_and_are_retried_once(): void
    {
        $attempts = 0;
        $down = false; // false: throttled once, then accepted; true: the server keeps failing
        Http::fake([
            'oauth2.googleapis.com/token' => Http::response(['access_token' => 'ya29.test']),
            'fcm.googleapis.com/*' => function () use (&$attempts, &$down) {
                $attempts++;
                if ($down) {
                    return Http::response($this->fcmError(503, 'UNAVAILABLE'), 503, ['Retry-After' => '120']);
                }

                return $attempts === 1
                    ? Http::response($this->fcmError(429, 'RESOURCE_EXHAUSTED', ['details' => [['errorCode' => 'QUOTA_EXCEEDED']]]), 429, ['Retry-After' => '3'])
                    : Http::response(['name' => 'projects/uec-test/messages/3']);
            },
        ]);

        $this->assertSame(['t1' => FcmClient::RESULT_OK], app(FcmClient::class)->sendMany(['t1'], 'T', 'B'));
        Sleep::assertSlept(fn ($duration) => $duration->totalSeconds === 3.0, 1);

        // A server that keeps failing is retried once only, and the wait is capped.
        [$attempts, $down] = [0, true];
        $this->assertSame(['t1' => FcmClient::RESULT_ERROR], app(FcmClient::class)->sendMany(['t1'], 'T', 'B'));
        $this->assertSame(2, $attempts);
        Sleep::assertSlept(fn ($duration) => $duration->totalSeconds === 5.0, 1);
    }

    public function test_service_account_file_defaults_to_storage_credentials_and_accepts_relative_paths(): void
    {
        $fcm = app(FcmClient::class);

        config(['services.firebase.credentials' => '']);
        $this->assertSame(storage_path('credentials/firebase.json'), $fcm->credentialsPath());
        config(['services.firebase.credentials' => '/etc/uec/firebase.json']);
        $this->assertSame('/etc/uec/firebase.json', $fcm->credentialsPath());

        // A relative path is read from the project root (never the real storage/credentials file).
        $relative = 'storage/framework/testing/fcm-'.uniqid().'.json';
        @mkdir(dirname(base_path($relative)), 0777, true);
        file_put_contents(base_path($relative), json_encode(['client_email' => 'file@uec-test.iam.gserviceaccount.com', 'private_key' => 'k']));
        try {
            config(['services.firebase.credentials_base64' => null, 'services.firebase.credentials' => $relative]);
            $this->assertSame('file@uec-test.iam.gserviceaccount.com', $fcm->credentials()['client_email']);
            $this->assertTrue($fcm->isConfigured());
        } finally {
            @unlink(base_path($relative));
        }
    }

    public function test_devices_not_seen_for_months_are_pruned(): void
    {
        $user = User::factory()->create();
        $recent = $user->devices()->create(['token' => 'recent', 'platform' => 'ios', 'last_seen_at' => now()->subDays(10)]);
        $user->devices()->create(['token' => 'stale', 'platform' => 'android', 'last_seen_at' => now()->subDays(271)]);
        $legacy = $user->devices()->create(['token' => 'never-seen', 'platform' => 'android']);
        $legacy->forceFill(['updated_at' => now()->subDays(300)])->saveQuietly();

        $this->artisan('uec:prune')->assertSuccessful();

        $this->assertSame(['recent'], Device::query()->pluck('token')->all());
        $this->assertTrue($recent->exists);
    }

    public function test_admin_sends_a_test_push_to_an_accounts_devices(): void
    {
        Http::fake([
            'oauth2.googleapis.com/token' => Http::response(['access_token' => 'ya29.test']),
            'fcm.googleapis.com/*' => fn (Request $r) => $r['message']['token'] === 'old-phone'
                ? Http::response($this->fcmError(404, 'NOT_FOUND', ['details' => [['errorCode' => 'UNREGISTERED']]]), 404)
                : Http::response(['name' => 'projects/uec-test/messages/4']),
        ]);
        $admin = User::factory()->withRole('super_admin')->create(['email' => 'ops@uec.org.ng']);
        $admin->devices()->create(['token' => 'my-phone', 'platform' => 'ios']);
        $admin->devices()->create(['token' => 'old-phone', 'platform' => 'android']);
        $this->actingAs($admin);

        Livewire::test(Integrations::class)
            ->assertSet('testEmail', 'ops@uec.org.ng')
            ->call('test', 'firebase')
            ->assertSet('results.firebase.ok', true)
            ->assertSet('results.firebase.message', 'Sent to 1 of 2 device(s). Removed 1 expired registration(s).')
            // An account without devices: credentials are fine, but nothing to send to.
            ->set('testEmail', User::factory()->create()->email)
            ->call('test', 'firebase')
            ->assertSet('results.firebase.ok', false)
            ->assertSee('has no registered devices')
            // Blank: credentials check only.
            ->set('testEmail', '')
            ->call('test', 'firebase')
            ->assertSet('results.firebase.ok', true)
            ->assertSet('results.firebase.message', 'Connection successful.');

        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'fcm.googleapis.com')
            && $r['message']['token'] === 'my-phone'
            && $r['message']['data'] === ['route' => '/tabs/home', 'type' => 'test']);
        $this->assertSame(['my-phone'], $admin->devices()->pluck('token')->all());
        $this->assertDatabaseHas('audit_logs', ['action' => 'integration.tested']);
    }
}
