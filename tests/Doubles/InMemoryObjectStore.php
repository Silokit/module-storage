<?php

declare(strict_types=1);

namespace SiloKit\Storage\Tests\Doubles;

use SiloKit\Contracts\Storage\ObjectStore;
use SiloKit\Storage\Store\StorePath;

/**
 * A store in memory that follows the ObjectStore contract (it passes the adapter conformance suite),
 * can be made to fail, can have its content tampered with, and refuses calls made inside a unit of work.
 */
final class InMemoryObjectStore implements ObjectStore
{
    /** @var array<string, array{content: string, type: string}> */
    public array $files = [];
    public bool $down = false;
    public bool $deleteFails = false;
    public int $calls = 0;

    public function __construct(private readonly string $storeId = 'primary', private readonly ?Work $work = null)
    {
    }

    public function storeId(): string
    {
        return $this->storeId;
    }

    public function put(string $path, $content, int $sizeBytes, string $contentType): void
    {
        $this->enter($path);
        if (isset($this->files[$path])) {
            throw StorePath::unavailable('This path is already written.');
        }
        $bytes = (string) stream_get_contents($content);
        if (\strlen($bytes) !== $sizeBytes) {
            throw StorePath::unavailable('The file was not written whole.');
        }
        $this->files[$path] = ['content' => $bytes, 'type' => $contentType];
    }

    public function get(string $path)
    {
        $this->enter($path);
        $file = $this->files[$path] ?? throw StorePath::unavailable('The file is not in the store.');
        $stream = fopen('php://memory', 'w+b');
        fwrite($stream, $file['content']);
        rewind($stream);

        return $stream;
    }

    public function delete(string $path): void
    {
        $this->enter($path);
        if ($this->deleteFails) {
            throw StorePath::unavailable('The file could not be deleted.');
        }
        unset($this->files[$path]);
    }

    public function exists(string $path): bool
    {
        $this->enter($path);

        return isset($this->files[$path]);
    }

    public function tamper(string $path, string $content): void
    {
        $this->files[$path]['content'] = $content;
    }

    private function enter(string $path): void
    {
        StorePath::check($path);
        $this->calls++;
        if ($this->work?->open) {
            throw new \LogicException('A provider call inside a unit of work.');
        }
        if ($this->down) {
            throw StorePath::unavailable('The store is down.');
        }
    }
}
