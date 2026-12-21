<?php

namespace App\Integrations\Firebase;

use App\Integrations\Concerns\LogsIntegrationCalls;
use App\Integrations\IntegrationException;
use App\Models\IntegrationLog;
use Firebase\JWT\JWT;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

/**
 * Firebase Cloud Messaging HTTP v1 using a service account (OAuth2 JWT bearer grant).
 * Payload contract (backend-handoff H.1):
 *   notification: {title, body}, data: {route, type}
 */
class FcmClient
{
    use LogsIntegrationCalls;

    public const RESULT_OK = 'ok';

    public const RESULT_INVALID_TOKEN = 'invalid_token';

    public const RESULT_ERROR = 'error';

    protected function integrationName(): string
    {
        return 'firebase';
    }

    public function isConfigured(): bool
    {
        return filled(config('services.firebase.project_id')) && $this->credentials() !== null;
    }

    /** @return array{client_email: string, private_key: string, token_uri?: string}|null */
    public function credentials(): ?array
    {
        $raw = null;
        if ($b64 = config('services.firebase.credentials_base64')) {
            $raw = base64_decode((string) $b64, true) ?: null;
        } elseif (is_readable($path = $this->credentialsPath())) {
            $raw = file_get_contents($path) ?: null;
        }
        $json = $raw ? json_decode($raw, true) : null;

        return is_array($json) && isset($json['client_email'], $json['private_key']) ? $json : null;
    }

    /**
     * FIREBASE_CREDENTIALS as given (a relative path is taken from the project root), or by default
     * storage/credentials/firebase.json: gitignored, outside every storage disk and the web root,
     * and on a server it lives in shared/storage, so it survives every release.
     */
    public function credentialsPath(): string
    {
        $path = trim((string) config('services.firebase.credentials'));
        if ($path === '') {
            return storage_path('credentials/firebase.json');
        }

        return preg_match('#^(/|[A-Za-z]:[\\\\/])#', $path) ? $path : base_path($path);
    }

    public function accessToken(): string
    {
        $creds = $this->credentials();
        if (! $creds || ! filled(config('services.firebase.project_id'))) {
            throw IntegrationException::notConfigured('firebase');
        }

        return Cache::remember('fcm:access_token:'.sha1($creds['client_email']), 3300, function () use ($creds) {
            $tokenUri = $creds['token_uri'] ?? 'https://oauth2.googleapis.com/token';
            $now = time();
            $assertion = JWT::encode([
                'iss' => $creds['client_email'],
                'scope' => 'https://www.googleapis.com/auth/firebase.messaging',
                'aud' => $tokenUri,
                'iat' => $now,
                'exp' => $now + 3600,
            ], $creds['private_key'], 'RS256');

            $response = $this->call('oauth.token', 'POST', $tokenUri, fn () => $this->http(10)->asForm()->post($tokenUri, [
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                'assertion' => $assertion,
            ]));

            if (! $response->successful() || ! $response->json('access_token')) {
                throw new IntegrationException('firebase', 'Could not obtain an FCM access token.', $response->status());
            }

            return (string) $response->json('access_token');
        });
    }

    /**
     * Send one message per token, concurrently. Returns token => result.
     *
     * Sends that fail for a temporary reason are retried once: an expired access token (401)
     * gets a fresh token, and quota or server errors (429, 5xx, no response) wait for the
     * Retry-After the server gives, up to services.firebase.retry_max_wait seconds.
     *
     * @param  list<string>  $tokens
     * @param  array<string, string>  $data
     * @return array<string, string>
     */
    public function sendMany(array $tokens, string $title, string $body, array $data = []): array
    {
        if ($tokens === []) {
            return [];
        }

        $results = [];
        foreach (array_chunk(array_values(array_unique($tokens)), max(1, (int) config('uec.push.concurrency', 20))) as $chunk) {
            $started = hrtime(true);
            $outcomes = $this->sendChunk($chunk, $title, $body, $data);

            $retry = array_keys(array_filter($outcomes, fn (array $o) => $o['retry']));
            if ($retry !== []) {
                if (array_filter($outcomes, fn (array $o) => $o['status'] === 401)) {
                    $this->forgetAccessToken();
                }
                $wait = min((int) config('services.firebase.retry_max_wait', 5), max(array_map(fn ($t) => $outcomes[$t]['retry_after'], $retry)));
                if ($wait > 0) {
                    Sleep::for($wait)->seconds();
                }
                $outcomes = array_replace($outcomes, $this->sendChunk($retry, $title, $body, $data));
            }

            $ok = 0;
            foreach ($chunk as $token) {
                $results[$token] = $outcomes[$token]['result'];
                $ok += $results[$token] === self::RESULT_OK ? 1 : 0;
            }
            $this->writeBatchLog(count($chunk), $ok, $started);
        }

        return $results;
    }

    /**
     * @param  list<string>  $tokens
     * @param  array<string, string>  $data
     * @return array<string, array{result: string, retry: bool, retry_after: int, status: ?int}>
     */
    private function sendChunk(array $tokens, string $title, string $body, array $data): array
    {
        $accessToken = $this->accessToken();
        $url = sprintf('https://fcm.googleapis.com/v1/projects/%s/messages:send', config('services.firebase.project_id'));

        $responses = Http::pool(fn (Pool $pool) => array_map(
            fn (string $token) => $pool->as($token)->withToken($accessToken)->acceptJson()->timeout((int) config('services.firebase.timeout', 10))
                ->post($url, ['message' => $this->message($token, $title, $body, $data)]),
            $tokens,
        ));

        $outcomes = [];
        foreach ($tokens as $token) {
            $response = $responses[$token] ?? null;
            $response = $response instanceof Response ? $response : null;
            $status = $response?->status();
            $outcomes[$token] = [
                'result' => $this->classify($response),
                'retry' => $response === null || in_array($status, [401, 429, 500, 502, 503, 504], true),
                'retry_after' => $response && is_numeric($response->header('Retry-After')) ? (int) $response->header('Retry-After') : 1,
                'status' => $status,
            ];
        }

        return $outcomes;
    }

    /** @param array<string, string> $data */
    private function message(string $token, string $title, string $body, array $data): array
    {
        $android = ['sound' => 'default'];
        if ($channel = config('services.firebase.android_channel_id')) {
            $android['channel_id'] = (string) $channel;
        }

        return [
            'token' => $token,
            'notification' => ['title' => $title, 'body' => $body],
            'data' => array_map('strval', $data),
            'android' => ['priority' => 'HIGH', 'notification' => $android],
            'apns' => ['headers' => ['apns-priority' => '10'], 'payload' => ['aps' => ['sound' => 'default']]],
        ];
    }

    /**
     * Only errors about the token itself remove the device. INVALID_ARGUMENT also covers a bad
     * payload (e.g. data too large), which must never prune every device it was sent to.
     */
    private function classify(?Response $response): string
    {
        if ($response === null) {
            return self::RESULT_ERROR;
        }
        if ($response->successful()) {
            return self::RESULT_OK;
        }

        $codes = array_filter(array_merge(
            array_column((array) $response->json('error.details', []), 'errorCode'),
            [$response->json('error.status')],
        ));

        if (array_intersect($codes, ['UNREGISTERED', 'SENDER_ID_MISMATCH']) || $response->status() === 404) {
            return self::RESULT_INVALID_TOKEN;
        }
        if (in_array('INVALID_ARGUMENT', $codes, true) && $this->blamesToken($response)) {
            return self::RESULT_INVALID_TOKEN;
        }

        return self::RESULT_ERROR;
    }

    private function blamesToken(Response $response): bool
    {
        foreach ((array) $response->json('error.details', []) as $detail) {
            foreach ((array) ($detail['fieldViolations'] ?? []) as $violation) {
                if (($violation['field'] ?? null) === 'message.token') {
                    return true;
                }
            }
        }

        return str_contains(strtolower((string) $response->json('error.message')), 'registration token');
    }

    private function forgetAccessToken(): void
    {
        Cache::forget('fcm:access_token:'.sha1($this->credentials()['client_email'] ?? ''));
    }

    private function writeBatchLog(int $count, int $ok, int $started): void
    {
        IntegrationLog::query()->create([
            'integration' => 'firebase',
            'operation' => "messages.send x{$count}",
            'method' => 'POST',
            'endpoint' => '/v1/projects/{project}/messages:send',
            'status_code' => $ok === $count ? 200 : null,
            'success' => $ok > 0 || $count === 0,
            'duration_ms' => (int) ((hrtime(true) - $started) / 1_000_000),
            'error' => $ok === $count ? null : ($count - $ok).' of '.$count.' messages not delivered',
        ]);
    }

    public function ping(): bool
    {
        $this->forgetAccessToken();

        return $this->accessToken() !== '';
    }
}
