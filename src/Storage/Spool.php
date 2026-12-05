<?php

declare(strict_types=1);

namespace SiloKit\Storage;

use SiloKit\Contracts\Error\ContractViolation;
use SiloKit\Contracts\Error\ErrorCode;
use SiloKit\Contracts\Error\SiloKitException;
use SiloKit\Contracts\Storage\StorageRules;

/**
 * A file copied once into a temporary stream (memory, then disk past 2 MiB) while its size, SHA-256 and
 * first bytes are measured by the server (rule storage.write: the caller never supplies them). Reading
 * stops one byte past the ceiling, so an oversized upload is never held whole.
 *
 * @internal
 */
final class Spool
{
    private const CHUNK = 65536;

    /** @param resource $stream */
    private function __construct(
        public readonly mixed $stream,
        public readonly int $sizeBytes,
        public readonly string $sha256,
        public readonly string $head,
    ) {
    }

    /**
     * @param mixed $content a readable stream
     * @throws ContractViolation VALIDATION_FAILED (not a stream, or larger than the ceiling)
     */
    public static function upload(mixed $content, int $ceilingBytes): self
    {
        if (!\is_resource($content) || get_resource_type($content) !== 'stream') {
            throw ContractViolation::validation('File content is a readable stream.');
        }

        return self::copy($content, $ceilingBytes, static fn () => ContractViolation::validation("The file is larger than this Silo's limit of {$ceilingBytes} bytes."));
    }

    /**
     * Copies a store's content, measuring it for the integrity check (rule storage.read).
     *
     * @param resource $content
     */
    public static function download(mixed $content, int $ceilingBytes): self
    {
        return self::copy($content, $ceilingBytes, static fn () => new SiloKitException(ErrorCode::StorageUnavailable, 'Stored content is larger than recorded.'));
    }

    /** @param resource $content @param callable(): \Throwable $tooLarge */
    private static function copy(mixed $content, int $ceilingBytes, callable $tooLarge): self
    {
        $temp = fopen('php://temp/maxmemory:2097152', 'w+b') ?: throw new SiloKitException(ErrorCode::StorageUnavailable, 'No temporary space.');
        $hash = hash_init('sha256');
        $size = 0;
        $head = '';
        try {
            while (!feof($content)) {
                $chunk = fread($content, self::CHUNK);
                if ($chunk === false) {
                    throw new SiloKitException(ErrorCode::StorageUnavailable, 'The content could not be read.');
                }
                if ($chunk === '') {
                    continue;
                }
                $size += \strlen($chunk);
                if ($size > $ceilingBytes) {
                    throw $tooLarge();
                }
                if (\strlen($head) < StorageRules::SNIFF_BYTES) {
                    $head .= substr($chunk, 0, StorageRules::SNIFF_BYTES - \strlen($head));
                }
                hash_update($hash, $chunk);
                if (fwrite($temp, $chunk) !== \strlen($chunk)) {
                    throw new SiloKitException(ErrorCode::StorageUnavailable, 'No temporary space.');
                }
            }
        } catch (\Throwable $e) {
            fclose($temp);

            throw $e;
        }
        rewind($temp);

        return new self($temp, $size, 'sha256:' . hash_final($hash), $head);
    }

    public function rewind(): void
    {
        rewind($this->stream);
    }

    public function close(): void
    {
        if (\is_resource($this->stream)) {
            fclose($this->stream);
        }
    }
}
