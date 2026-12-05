<?php

declare(strict_types=1);

namespace SiloKit\Storage\Store;

use SiloKit\Contracts\Storage\ObjectStore;

/**
 * An S3-compatible bucket (store provider `s3`) through the official SDK, `aws/aws-sdk-php`, which an
 * installation adds only when it uses this provider (D44 S6). Objects are written without an ACL, so
 * they keep the bucket's private default; no URL is ever produced (rule storage.private). Every SDK
 * failure is STORAGE_UNAVAILABLE.
 *
 * The client is an `Aws\S3\S3Client` (typed loosely so this class loads without the SDK).
 */
final class S3ObjectStore implements ObjectStore
{
    public function __construct(private readonly string $storeId, private readonly object $client, private readonly string $bucket)
    {
    }

    /** @param array{key: string, secret: string} $credentials */
    public static function connect(string $storeId, string $bucket, string $region, ?string $endpoint, array $credentials): self
    {
        if (!class_exists(\Aws\S3\S3Client::class)) {
            throw StorePath::unavailable("Store {$storeId} needs aws/aws-sdk-php.");
        }
        $options = ['version' => '2006-03-01', 'region' => $region, 'credentials' => ['key' => $credentials['key'], 'secret' => $credentials['secret']]];
        if ($endpoint !== null) {
            $options += ['endpoint' => $endpoint, 'use_path_style_endpoint' => true];
        }

        return new self($storeId, new \Aws\S3\S3Client($options), $bucket);
    }

    public function storeId(): string
    {
        return $this->storeId;
    }

    public function put(string $path, $content, int $sizeBytes, string $contentType): void
    {
        $this->call(fn () => $this->client->putObject([
            'Bucket' => $this->bucket, 'Key' => StorePath::check($path), 'Body' => $content,
            'ContentLength' => $sizeBytes, 'ContentType' => $contentType,
        ]), 'The file could not be stored.');
    }

    public function get(string $path)
    {
        $result = $this->call(fn () => $this->client->getObject(['Bucket' => $this->bucket, 'Key' => StorePath::check($path)]), 'The file could not be read.');
        $body = $result['Body'] ?? null;
        $stream = \is_object($body) && method_exists($body, 'detach') ? $body->detach() : null;

        return \is_resource($stream) ? $stream : throw StorePath::unavailable('The file could not be read.');
    }

    public function delete(string $path): void
    {
        $this->call(fn () => $this->client->deleteObject(['Bucket' => $this->bucket, 'Key' => StorePath::check($path)]), 'The file could not be deleted.');
    }

    public function exists(string $path): bool
    {
        return (bool) $this->call(fn () => $this->client->doesObjectExistV2($this->bucket, StorePath::check($path)), 'The store could not be reached.');
    }

    private function call(callable $call, string $failure): mixed
    {
        try {
            return $call();
        } catch (\SiloKit\Contracts\Error\SiloKitException $e) {
            throw $e;
        } catch (\Throwable $e) { // Aws\Exception\AwsException and transport errors
            throw StorePath::unavailable($failure, $e);
        }
    }
}
