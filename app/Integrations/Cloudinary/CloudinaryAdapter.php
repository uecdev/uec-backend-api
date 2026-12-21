<?php

namespace App\Integrations\Cloudinary;

use App\Integrations\IntegrationException;
use DateTimeInterface;
use League\Flysystem\Config;
use League\Flysystem\FileAttributes;
use League\Flysystem\FilesystemAdapter;
use League\Flysystem\UnableToCheckExistence;
use League\Flysystem\UnableToDeleteDirectory;
use League\Flysystem\UnableToDeleteFile;
use League\Flysystem\UnableToListContents;
use League\Flysystem\UnableToReadFile;
use League\Flysystem\UnableToRetrieveMetadata;
use League\Flysystem\UnableToWriteFile;
use League\MimeTypeDetection\ExtensionMimeTypeDetector;
use Throwable;

/**
 * The "cloudinary" storage disk: private media (hymn audio, solfa scans, feedback attachments)
 * stored on Cloudinary as delivery type "authenticated", so nothing is reachable without a link
 * the backend signs.
 *
 * A disk path such as "hymns/audio/12-vocal.mp3" becomes the asset "<folder>/hymns/audio/12-vocal"
 * of resource type "video" with format "mp3" (Cloudinary stores audio as video). Images are
 * "image"; everything else (PDF, text, …) is "raw", whose public id keeps its extension.
 */
class CloudinaryAdapter implements FilesystemAdapter
{
    private const VIDEO = ['mp3', 'm4a', 'aac', 'ogg', 'oga', 'opus', 'wav', 'flac', 'weba', 'mp4', 'm4v', 'mov', 'webm'];

    private const IMAGE = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'heic', 'heif', 'avif', 'bmp', 'tif', 'tiff'];

    public function __construct(
        private readonly CloudinaryClient $client,
        private readonly string $folder = '',
        private readonly string $delivery = 'download',
    ) {}

    /** @return array{public_id: string, resource_type: string, format: ?string} */
    public function asset(string $path): array
    {
        $path = trim($path, '/');
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        $resourceType = in_array($ext, self::VIDEO, true) ? 'video' : (in_array($ext, self::IMAGE, true) ? 'image' : 'raw');
        $id = $resourceType === 'raw' || $ext === '' ? $path : substr($path, 0, -strlen($ext) - 1);

        return [
            'public_id' => ltrim(trim($this->folder, '/').'/'.$id, '/'),
            'resource_type' => $resourceType,
            'format' => $resourceType === 'raw' || $ext === '' ? null : pathinfo($path, PATHINFO_EXTENSION),
        ];
    }

    /** Link for the app or the dashboard: expiring download link, or a signed CDN link (see config). */
    public function temporaryUrl(string $path, DateTimeInterface $expiresAt): string
    {
        $a = $this->asset($path);

        return $this->delivery === 'signed'
            ? $this->client->signedDeliveryUrl($a['public_id'], $a['resource_type'], $a['format'])
            : $this->client->privateDownloadUrl($a['public_id'], $a['resource_type'], $a['format'], $expiresAt);
    }

    public function fileExists(string $path): bool
    {
        try {
            $a = $this->asset($path);

            return $this->client->resource($a['public_id'], $a['resource_type']) !== null;
        } catch (Throwable $e) {
            throw UnableToCheckExistence::forLocation($path, $e);
        }
    }

    public function directoryExists(string $path): bool
    {
        return false; // Cloudinary folders are implicit; nothing in the app depends on them
    }

    public function write(string $path, string $contents, Config $config): void
    {
        $this->upload($path, $contents);
    }

    public function writeStream(string $path, $contents, Config $config): void
    {
        $this->upload($path, $contents);
    }

    public function read(string $path): string
    {
        try {
            $a = $this->asset($path);

            return $this->client->download($a['public_id'], $a['resource_type'], $a['format']);
        } catch (Throwable $e) {
            throw UnableToReadFile::fromLocation($path, $e->getMessage(), $e);
        }
    }

    public function readStream(string $path)
    {
        $stream = fopen('php://temp', 'w+b');
        fwrite($stream, $this->read($path));
        rewind($stream);

        return $stream;
    }

    public function delete(string $path): void
    {
        try {
            $a = $this->asset($path);
            $this->client->destroyAsset($a['public_id'], $a['resource_type']);
        } catch (Throwable $e) {
            throw UnableToDeleteFile::atLocation($path, $e->getMessage(), $e);
        }
    }

    public function deleteDirectory(string $path): void
    {
        throw UnableToDeleteDirectory::atLocation($path, 'Delete the files one by one on the cloudinary disk.');
    }

    public function createDirectory(string $path, Config $config): void
    {
        // Folders are created implicitly by uploads.
    }

    public function setVisibility(string $path, string $visibility): void
    {
        // Every asset on this disk is private ("authenticated").
    }

    public function visibility(string $path): FileAttributes
    {
        return new FileAttributes($path, null, 'private');
    }

    public function mimeType(string $path): FileAttributes
    {
        $mime = (new ExtensionMimeTypeDetector)->detectMimeTypeFromPath($path);
        if ($mime === null) {
            throw UnableToRetrieveMetadata::mimeType($path);
        }

        return new FileAttributes($path, null, null, null, $mime);
    }

    public function lastModified(string $path): FileAttributes
    {
        $meta = $this->metadata($path, 'lastModified');

        return new FileAttributes($path, null, null, strtotime($meta['created_at']) ?: null);
    }

    public function fileSize(string $path): FileAttributes
    {
        return new FileAttributes($path, $this->metadata($path, 'fileSize')['bytes']);
    }

    public function listContents(string $path, bool $deep): iterable
    {
        throw new UnableToListContents("Listing is not supported on the cloudinary disk ({$path}).");
    }

    public function move(string $source, string $destination, Config $config): void
    {
        $this->copy($source, $destination, $config);
        $this->delete($source);
    }

    public function copy(string $source, string $destination, Config $config): void
    {
        $this->upload($destination, $this->read($source));
    }

    /** @param string|resource $contents */
    private function upload(string $path, mixed $contents): void
    {
        try {
            $a = $this->asset($path);
            $this->client->uploadPrivate($a['public_id'], $a['resource_type'], $contents, basename($path));
        } catch (IntegrationException $e) {
            throw UnableToWriteFile::atLocation($path, $e->getMessage(), $e);
        }
    }

    /** @return array{bytes: int, created_at: string} */
    private function metadata(string $path, string $kind): array
    {
        try {
            $a = $this->asset($path);
            $meta = $this->client->resource($a['public_id'], $a['resource_type']);
        } catch (Throwable $e) {
            throw UnableToRetrieveMetadata::create($path, $kind, $e->getMessage(), $e);
        }
        if ($meta === null) {
            throw UnableToRetrieveMetadata::create($path, $kind, 'Not found on Cloudinary.');
        }

        return $meta;
    }
}
