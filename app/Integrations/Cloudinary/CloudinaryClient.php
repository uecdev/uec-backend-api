<?php

namespace App\Integrations\Cloudinary;

use App\Integrations\Concerns\LogsIntegrationCalls;
use App\Integrations\IntegrationException;

/**
 * Cloudinary Upload API with server-side signatures (no unsigned uploads).
 * Images are delivered with f_auto,q_auto for format/quality optimisation.
 */
class CloudinaryClient
{
    use LogsIntegrationCalls;

    protected function integrationName(): string
    {
        return 'cloudinary';
    }

    public function isConfigured(): bool
    {
        return filled(config('services.cloudinary.cloud_name'))
            && filled(config('services.cloudinary.api_key'))
            && filled(config('services.cloudinary.api_secret'));
    }

    /**
     * Upload an image with an incoming transformation (stored already transformed,
     * so original EXIF/GPS metadata is not retained).
     *
     * @return array{public_id: string, secure_url: string, width: int, height: int, bytes: int}
     */
    public function uploadImage(string $path, string $folder, ?string $publicId = null, ?string $transformation = null): array
    {
        if (! $this->isConfigured()) {
            throw IntegrationException::notConfigured('cloudinary');
        }

        $params = array_filter([
            'folder' => trim(config('services.cloudinary.folder').'/'.$folder, '/'),
            'public_id' => $publicId,
            'overwrite' => $publicId ? 'true' : null,
            'invalidate' => $publicId ? 'true' : null,
            'transformation' => $transformation,
            'timestamp' => (string) time(),
        ]);
        $params['signature'] = $this->sign($params);
        $params['api_key'] = (string) config('services.cloudinary.api_key');

        $url = sprintf('https://api.cloudinary.com/v1_1/%s/image/upload', config('services.cloudinary.cloud_name'));
        $response = $this->call('image.upload', 'POST', '/image/upload', fn () => $this->http((int) config('services.cloudinary.timeout', 30), 1)
            ->attach('file', fopen($path, 'r'), basename($path))
            ->post($url, $params));

        if (! $response->successful()) {
            throw new IntegrationException('cloudinary', (string) ($response->json('error.message') ?? 'Upload failed.'), $response->status());
        }

        return [
            'public_id' => (string) $response->json('public_id'),
            'secure_url' => (string) $response->json('secure_url'),
            'width' => (int) $response->json('width'),
            'height' => (int) $response->json('height'),
            'bytes' => (int) $response->json('bytes'),
        ];
    }

    public function destroy(string $publicId): bool
    {
        if (! $this->isConfigured()) {
            return false;
        }
        $params = ['public_id' => $publicId, 'timestamp' => (string) time(), 'invalidate' => 'true'];
        $params['signature'] = $this->sign($params);
        $params['api_key'] = (string) config('services.cloudinary.api_key');

        $url = sprintf('https://api.cloudinary.com/v1_1/%s/image/destroy', config('services.cloudinary.cloud_name'));

        return $this->call('image.destroy', 'POST', '/image/destroy', fn () => $this->http(15, 1)->asForm()->post($url, $params))->successful();
    }

    /** Optimised delivery URL: f_auto,q_auto plus an optional transformation. */
    public function deliveryUrl(string $publicId, ?string $transformation = null): string
    {
        $t = implode(',', array_filter(['f_auto', 'q_auto', $transformation]));

        return sprintf('https://res.cloudinary.com/%s/image/upload/%s/%s', config('services.cloudinary.cloud_name'), $t, $publicId);
    }

    /**
     * Upload a private asset (delivery type "authenticated": no public URL works without a
     * signature). Re-uploading the same public id replaces it and invalidates CDN copies.
     *
     * @param  string|resource  $contents
     * @return array{public_id: string, version: int, format: ?string, bytes: int, resource_type: string}
     */
    public function uploadPrivate(string $publicId, string $resourceType, mixed $contents, string $filename): array
    {
        $this->ensureConfigured();
        $params = [
            'public_id' => $publicId,
            'type' => 'authenticated',
            'overwrite' => 'true',
            'invalidate' => 'true',
            'timestamp' => (string) time(),
        ];
        $params['signature'] = $this->sign($params);
        $params['api_key'] = (string) config('services.cloudinary.api_key');

        $response = $this->call("{$resourceType}.upload", 'POST', "/{$resourceType}/upload", fn () => $this->http((int) config('services.cloudinary.upload_timeout', 300), 1)
            ->attach('file', $contents, $filename)
            ->post($this->apiUrl("{$resourceType}/upload"), $params));

        if (! $response->successful()) {
            throw new IntegrationException('cloudinary', (string) ($response->json('error.message') ?? 'Upload failed.'), $response->status());
        }

        return [
            'public_id' => (string) $response->json('public_id'),
            'version' => (int) $response->json('version'),
            'format' => $response->json('format'),
            'bytes' => (int) $response->json('bytes'),
            'resource_type' => (string) ($response->json('resource_type') ?? $resourceType),
        ];
    }

    /** Delete any asset. "not found" counts as deleted. */
    public function destroyAsset(string $publicId, string $resourceType, string $type = 'authenticated'): bool
    {
        $this->ensureConfigured();
        $params = ['public_id' => $publicId, 'type' => $type, 'invalidate' => 'true', 'timestamp' => (string) time()];
        $params['signature'] = $this->sign($params);
        $params['api_key'] = (string) config('services.cloudinary.api_key');

        $response = $this->call("{$resourceType}.destroy", 'POST', "/{$resourceType}/destroy", fn () => $this->http(15, 1)->asForm()->post($this->apiUrl("{$resourceType}/destroy"), $params));
        if (! $response->successful()) {
            throw new IntegrationException('cloudinary', (string) ($response->json('error.message') ?? 'Delete failed.'), $response->status());
        }

        return in_array($response->json('result'), ['ok', 'not found'], true);
    }

    /**
     * Time-limited link to a private asset through Cloudinary's download API: it stops working
     * at $expiresAt. Served from api.cloudinary.com (not the CDN).
     */
    public function privateDownloadUrl(string $publicId, string $resourceType, ?string $format, \DateTimeInterface $expiresAt, bool $attachment = false): string
    {
        $this->ensureConfigured();
        $params = array_filter([
            'public_id' => $publicId,
            'format' => $format,
            'type' => 'authenticated',
            'expires_at' => (string) $expiresAt->getTimestamp(),
            'attachment' => $attachment ? 'true' : null,
            'timestamp' => (string) time(),
        ], fn ($v) => $v !== null && $v !== '');
        $params['signature'] = $this->sign($params);
        $params['api_key'] = (string) config('services.cloudinary.api_key');
        ksort($params);

        return $this->apiUrl("{$resourceType}/download").'?'.http_build_query($params, '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * Signed CDN link to a private asset: fast and seekable, but it does NOT expire (anyone with
     * the link can use it until the asset is replaced or deleted).
     */
    public function signedDeliveryUrl(string $publicId, string $resourceType, ?string $format): string
    {
        $this->ensureConfigured();
        $asset = $format ? "{$publicId}.{$format}" : $publicId;
        $signature = substr(strtr(base64_encode(sha1($asset.config('services.cloudinary.api_secret'), true)), '+/', '-_'), 0, 8);

        return sprintf('https://res.cloudinary.com/%s/%s/authenticated/s--%s--/%s',
            config('services.cloudinary.cloud_name'), $resourceType, $signature, implode('/', array_map('rawurlencode', explode('/', $asset))));
    }

    /**
     * Asset metadata from the Admin API (rate-limited per hour; not used on hot paths).
     *
     * @return array{bytes: int, created_at: string, format: ?string}|null null when it does not exist
     */
    public function resource(string $publicId, string $resourceType, string $type = 'authenticated'): ?array
    {
        $this->ensureConfigured();
        $path = implode('/', array_map('rawurlencode', explode('/', $publicId)));
        $response = $this->call('resources.get', 'GET', "/resources/{$resourceType}/{$type}", fn () => $this->http(15, 1)
            ->withBasicAuth((string) config('services.cloudinary.api_key'), (string) config('services.cloudinary.api_secret'))
            ->get($this->apiUrl("resources/{$resourceType}/{$type}/{$path}")));

        if ($response->status() === 404) {
            return null;
        }
        if (! $response->successful()) {
            throw new IntegrationException('cloudinary', (string) ($response->json('error.message') ?? 'Lookup failed.'), $response->status());
        }

        return ['bytes' => (int) $response->json('bytes'), 'created_at' => (string) $response->json('created_at'), 'format' => $response->json('format')];
    }

    /** The bytes of a private asset (via a one-minute download link). */
    public function download(string $publicId, string $resourceType, ?string $format): string
    {
        $url = $this->privateDownloadUrl($publicId, $resourceType, $format, now()->addMinute());
        $response = $this->call("{$resourceType}.download", 'GET', "/{$resourceType}/download", fn () => $this->http((int) config('services.cloudinary.upload_timeout', 300), 1)->accept('*/*')->get($url));

        if (! $response->successful()) {
            throw new IntegrationException('cloudinary', (string) ($response->json('error.message') ?? 'Download failed.'), $response->status());
        }

        return $response->body();
    }

    private function apiUrl(string $endpoint): string
    {
        return sprintf('https://api.cloudinary.com/v1_1/%s/%s', config('services.cloudinary.cloud_name'), $endpoint);
    }

    private function ensureConfigured(): void
    {
        if (! $this->isConfigured()) {
            throw IntegrationException::notConfigured('cloudinary');
        }
    }

    public function ping(): bool
    {
        if (! $this->isConfigured()) {
            return false;
        }
        $url = sprintf('https://api.cloudinary.com/v1_1/%s/usage', config('services.cloudinary.cloud_name'));

        return $this->call('usage', 'GET', '/usage', fn () => $this->http(10, 0)
            ->withBasicAuth((string) config('services.cloudinary.api_key'), (string) config('services.cloudinary.api_secret'))
            ->get($url))->successful();
    }

    /** Cloudinary signature: SHA-1 of sorted "k=v&k=v" params + api_secret. */
    private function sign(array $params): string
    {
        ksort($params);
        $toSign = implode('&', array_map(fn ($k, $v) => "{$k}={$v}", array_keys($params), $params));

        return sha1($toSign.config('services.cloudinary.api_secret'));
    }
}
