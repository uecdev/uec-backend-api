<?php

namespace Tests\Feature;

use App\Integrations\Cloudinary\CloudinaryAdapter;
use App\Integrations\Cloudinary\CloudinaryClient;
use App\Livewire\Admin\Content\Hymns\Form as HymnForm;
use App\Models\Feedback;
use App\Models\FeedbackAttachment;
use App\Models\Hymn;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

/** Private media on Cloudinary: authenticated uploads, expiring links, deletes, and moving existing files. */
class CloudinaryMediaTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.cloudinary.cloud_name' => 'uec-test',
            'services.cloudinary.api_key' => 'key123',
            'services.cloudinary.api_secret' => 'secret',
            'services.cloudinary.folder' => 'uec',
            'uec.media.private_disk' => 'cloudinary',
        ]);
    }

    private function fakeCloudinary(): void
    {
        Http::fake([
            'api.cloudinary.com/v1_1/uec-test/*/upload' => fn (Request $r) => Http::response([
                'public_id' => $this->field($r, 'public_id'), 'version' => 1734770000, 'bytes' => 1024,
                'resource_type' => explode('/', parse_url($r->url(), PHP_URL_PATH))[3],
            ]),
            'api.cloudinary.com/v1_1/uec-test/*/destroy' => Http::response(['result' => 'ok']),
            'api.cloudinary.com/v1_1/uec-test/*/download*' => Http::response('file-bytes'),
        ]);
    }

    private function field(Request $r, string $name): ?string
    {
        $fields = $r->isMultipart() ? collect($r->data())->pluck('contents', 'name')->all() : $r->data();

        return isset($fields[$name]) ? (string) $fields[$name] : null;
    }

    /** Recompute Cloudinary's API signature: sorted params (minus file/api_key/signature) + secret, SHA-1. */
    private function validSignature(array $params): bool
    {
        $signature = $params['signature'] ?? '';
        unset($params['signature'], $params['api_key'], $params['file']);
        ksort($params);

        return hash_equals(sha1(implode('&', array_map(fn ($k, $v) => "{$k}={$v}", array_keys($params), $params)).'secret'), $signature);
    }

    public function test_paths_map_to_cloudinary_resource_types(): void
    {
        $adapter = new CloudinaryAdapter(app(CloudinaryClient::class), 'uec/private');

        $this->assertSame(['public_id' => 'uec/private/hymns/audio/12-vocal', 'resource_type' => 'video', 'format' => 'mp3'], $adapter->asset('hymns/audio/12-vocal.mp3'));
        $this->assertSame(['public_id' => 'uec/private/hymns/solfa/h1', 'resource_type' => 'image', 'format' => 'JPG'], $adapter->asset('hymns/solfa/h1.JPG'));
        $this->assertSame(['public_id' => 'uec/private/feedback/f1/doc.pdf', 'resource_type' => 'raw', 'format' => null], $adapter->asset('feedback/f1/doc.pdf'));
    }

    public function test_admin_audio_upload_is_private_and_the_app_gets_an_expiring_link(): void
    {
        $this->fakeCloudinary();
        $this->actingAs(User::factory()->withRole('super_admin')->create());
        $hymn = Hymn::factory()->create(['number' => 12]);

        Livewire::test(HymnForm::class, ['hymn' => $hymn->id])
            ->set('newAudio', UploadedFile::fake()->create('vocal.mp3', 500, 'audio/mpeg'))
            ->set('newAudioLabel', 'Vocal')->set('newAudioDuration', 134)
            ->call('uploadAudio')->assertHasNoErrors();

        $audio = $hymn->audio()->sole();
        $publicId = 'uec/private/'.substr($audio->storage_path, 0, -4);
        Http::assertSent(function (Request $r) use ($publicId) {
            $fields = collect($r->data())->pluck('contents', 'name')->except('file')->map(fn ($v) => (string) $v)->all();

            return $r->url() === 'https://api.cloudinary.com/v1_1/uec-test/video/upload'
                && $fields['public_id'] === $publicId
                && $fields['type'] === 'authenticated'
                && $this->validSignature($fields);
        });

        // A premium member's app receives a download link that expires with the configured TTL.
        $member = $this->member();
        Subscription::factory()->create(['user_id' => $member->id]);
        $url = $this->getJson("/api/v1/hymns/{$hymn->id}", $this->tokenFor($member))->assertOk()->json('data.audio.0.url');

        $this->assertStringStartsWith('https://api.cloudinary.com/v1_1/uec-test/video/download?', $url);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $this->assertSame([$publicId, 'mp3', 'authenticated', 'key123'], [$query['public_id'], $query['format'], $query['type'], $query['api_key']]);
        $this->assertEqualsWithDelta(now()->addMinutes(15)->getTimestamp(), (int) $query['expires_at'], 5);
        $this->assertTrue($this->validSignature($query));

        // Removing the track deletes the asset (type authenticated, CDN invalidated).
        Livewire::test(HymnForm::class, ['hymn' => $hymn->id])->call('deleteAudio', $audio->id);
        Http::assertSent(fn (Request $r) => $r->url() === 'https://api.cloudinary.com/v1_1/uec-test/video/destroy'
            && $r['public_id'] === $publicId && $r['type'] === 'authenticated' && $r['invalidate'] === 'true' && $this->validSignature($r->data()));
    }

    public function test_signed_delivery_mode_gives_cdn_links(): void
    {
        config(['filesystems.disks.cloudinary.delivery' => 'signed']);
        Storage::forgetDisk('cloudinary');

        $url = Storage::disk('cloudinary')->temporaryUrl('hymns/audio/12-vocal.mp3', now()->addMinutes(15));

        $signature = substr(strtr(base64_encode(sha1('uec/private/hymns/audio/12-vocal.mp3secret', true)), '+/', '-_'), 0, 8);
        $this->assertSame("https://res.cloudinary.com/uec-test/video/authenticated/s--{$signature}--/uec/private/hymns/audio/12-vocal.mp3", $url);
    }

    public function test_feedback_attachments_go_to_cloudinary_and_open_for_admins(): void
    {
        $this->fakeCloudinary();

        $this->post('/api/v1/feedback', [
            'type' => 'bug', 'message' => 'See attached',
            'attachments' => [UploadedFile::fake()->create('doc.pdf', 100, 'application/pdf')],
        ], ['Accept' => 'application/json'])->assertCreated();

        $attachment = Feedback::query()->sole()->attachments()->sole();
        $this->assertSame('cloudinary', $attachment->disk);
        Http::assertSent(fn (Request $r) => $r->url() === 'https://api.cloudinary.com/v1_1/uec-test/raw/upload'
            && $this->field($r, 'public_id') === 'uec/private/'.$attachment->path);

        $this->actingAs(User::factory()->withRole('super_admin')->create());
        $redirect = $this->get(route('admin.files.feedback', $attachment))->assertRedirect()->headers->get('Location');
        $this->assertStringStartsWith('https://api.cloudinary.com/v1_1/uec-test/raw/download?', $redirect);
        $this->assertStringContainsString('public_id='.rawurlencode('uec/private/'.$attachment->path), $redirect);
    }

    public function test_disk_round_trip_used_by_the_health_check(): void
    {
        $this->fakeCloudinary();
        $disk = Storage::disk('cloudinary');

        $disk->put('healthchecks/check.txt', 'file-bytes');
        $this->assertSame('file-bytes', $disk->get('healthchecks/check.txt'));
        $disk->delete('healthchecks/check.txt');

        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/raw/upload') && $this->field($r, 'public_id') === 'uec/private/healthchecks/check.txt');
        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/raw/download?'));
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/raw/destroy'));
    }

    public function test_existing_local_files_are_copied_to_cloudinary(): void
    {
        $this->fakeCloudinary();
        Storage::fake('local');
        $hymn = Hymn::factory()->create();
        $audio = $hymn->audio()->create(['label' => 'Vocal', 'storage_path' => 'hymns/audio/1-vocal.mp3', 'duration_seconds' => 60, 'size_bytes' => 3, 'position' => 1]);
        Storage::disk('local')->put($audio->storage_path, 'mp3');
        $hymn->audio()->create(['label' => 'Gone', 'storage_path' => 'hymns/audio/1-gone.mp3', 'duration_seconds' => 60, 'size_bytes' => 3, 'position' => 2]);
        $feedback = Feedback::query()->create(['type' => 'bug', 'message' => 'x', 'status' => 'new']);
        $attachment = $feedback->attachments()->create(['disk' => 'local', 'path' => 'feedback/f1/s.png', 'original_name' => 's.png', 'mime' => 'image/png', 'size' => 3]);
        Storage::disk('local')->put($attachment->path, 'png');

        $this->artisan('uec:media:to-cloudinary', ['--dry-run' => true])->assertSuccessful();
        Http::assertNothingSent();
        $this->assertSame('local', $attachment->fresh()->disk);

        $this->artisan('uec:media:to-cloudinary')
            ->expectsOutputToContain('missing  hymns/audio/1-gone.mp3')
            ->expectsOutputToContain('Copied 2, missing 1, failed 0')
            ->assertSuccessful();

        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/video/upload') && $this->field($r, 'public_id') === 'uec/private/hymns/audio/1-vocal');
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/image/upload') && $this->field($r, 'public_id') === 'uec/private/feedback/f1/s');
        $this->assertSame('cloudinary', FeedbackAttachment::query()->sole()->disk);
        Storage::disk('local')->assertExists($audio->storage_path); // originals are kept
    }
}
