<?php

declare(strict_types=1);

namespace SiloKit\Storage\Store;

use SiloKit\Contracts\Storage\ObjectStore;

/**
 * A Google Cloud Storage bucket (store provider `gcs`) through the official SDK,
 * `google/cloud-storage`, which an installation adds only when it uses this provider (D44 S6). Objects
 * are uploaded without a predefined ACL, so they keep the bucket's private default; no URL is ever
 * produced (rule storage.private). Every SDK failure is STORAGE_UNAVAILABLE.
 *
 * The bucket is a `Google\Cloud\Storage\Bucket` (typed loosely so this class loads without the SDK).
 */
final class GcsObjectStore implements ObjectStore
{
    public function __construct(private readonly string $storeId, private readonly object $bucket)
    {
    }

    /** @param array<string, mixed> $serviceAccount the service account key (JSON, decoded) */
    public static function connect(string $storeId, string $bucket, array $serviceAccount): self
    {
        if (!class_exists(\Google\Cloud\Storage\StorageClient::class)) {
            throw StorePath::unavailable("Store {$storeId} needs google/cloud-storage.");
        }

        return new self($storeId, (new \Google\Cloud\Storage\StorageClient(['keyFile' => $serviceAccount]))->bucket($bucket));
    }

    public function storeId(): string
    {
        return $this->storeId;
    }

    public function put(string $path, $content, int $sizeBytes, string $contentType): void
    {
        $this->call(fn () => $this->bucket->upload($content, ['name' => StorePath::check($path), 'metadata' => ['contentType' => $contentType]]),
            'The file could not be stored.');
    }

    public function get(string $path)
    {
        $body = $this->call(fn () => $this->bucket->object(StorePath::check($path))->downloadAsStream(), 'The file could not be read.');
        $stream = \is_object($body) && method_exists($body, 'detach') ? $body->detach() : null;

        return \is_resource($stream) ? $stream : throw StorePath::unavailable('The file could not be read.');
    }

    public function delete(string $path): void
    {
        $object = $this->bucket->object(StorePath::check($path));
        $this->call(function () use ($object): void {
            if ($object->exists()) {
                $object->delete();
            }
        }, 'The file could not be deleted.');
    }

    public function exists(string $path): bool
    {
        return (bool) $this->call(fn () => $this->bucket->object(StorePath::check($path))->exists(), 'The store could not be reached.');
    }

    private function call(callable $call, string $failure): mixed
    {
        try {
            return $call();
        } catch (\SiloKit\Contracts\Error\SiloKitException $e) {
            throw $e;
        } catch (\Throwable $e) { // Google\Cloud\Core\Exception\ServiceException and transport errors
            throw StorePath::unavailable($failure, $e);
        }
    }
}
