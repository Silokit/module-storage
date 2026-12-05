<?php

declare(strict_types=1);

namespace SiloKit\Storage\Store;

use SiloKit\Contracts\Storage\ObjectStore;

/**
 * A directory on the server's own disk (store provider `local`). The directory is set by the
 * installation's runtime configuration, never by a contract document, and should sit outside the web
 * root and outlive releases. Files are written to a temporary name and renamed, so a reader never sees
 * half a file; directories are created 0700 and files 0600.
 */
final class LocalObjectStore implements ObjectStore
{
    public function __construct(private readonly string $storeId, private readonly string $root)
    {
    }

    public function storeId(): string
    {
        return $this->storeId;
    }

    public function put(string $path, $content, int $sizeBytes, string $contentType): void
    {
        $file = $this->file($path);
        if (is_file($file)) {
            throw StorePath::unavailable('This path is already written.');
        }
        $dir = \dirname($file);
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw StorePath::unavailable('The store directory could not be created.');
        }
        $temp = $file . '.' . bin2hex(random_bytes(8)) . '.part';
        $out = @fopen($temp, 'xb') ?: throw StorePath::unavailable('The file could not be written.');
        try {
            $copied = stream_copy_to_stream($content, $out);
            $closed = fclose($out);
            if ($copied !== $sizeBytes || !$closed) {
                throw StorePath::unavailable('The file was not written whole.');
            }
            @chmod($temp, 0600);
            if (!@rename($temp, $file)) {
                throw StorePath::unavailable('The file could not be written.');
            }
        } finally {
            if (is_file($temp)) {
                @unlink($temp);
            }
        }
    }

    public function get(string $path)
    {
        $file = $this->file($path);

        return (is_file($file) ? @fopen($file, 'rb') : false) ?: throw StorePath::unavailable('The file is not in the store.');
    }

    public function delete(string $path): void
    {
        $file = $this->file($path);
        if (is_file($file) && !@unlink($file) && is_file($file)) {
            throw StorePath::unavailable('The file could not be deleted.');
        }
    }

    public function exists(string $path): bool
    {
        return is_file($this->file($path));
    }

    private function file(string $path): string
    {
        StorePath::check($path);
        $root = realpath($this->root);
        if ($root === false || !is_dir($root)) {
            throw StorePath::unavailable("Store {$this->storeId}'s directory does not exist.");
        }

        return $root . \DIRECTORY_SEPARATOR . str_replace('/', \DIRECTORY_SEPARATOR, $path);
    }
}
