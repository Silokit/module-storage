<?php

declare(strict_types=1);

namespace SiloKit\Storage\Tests\Conformance;

use SiloKit\Contracts\Error\ErrorCode;
use SiloKit\Contracts\Error\SiloKitException;
use SiloKit\Contracts\Storage\ObjectStore;
use SiloKit\Storage\Store\LocalObjectStore;

final class LocalObjectStoreConformanceTest extends ObjectStoreConformanceTestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/silokit-storage-' . bin2hex(random_bytes(6));
        mkdir($this->root, 0700);
    }

    protected function tearDown(): void
    {
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) {
            $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        }
        rmdir($this->root);
    }

    protected function store(): ObjectStore
    {
        return new LocalObjectStore('disk', $this->root);
    }

    public function testFilesLandUnderTheRootAtTheStoragePathAndNoPartFileRemains(): void
    {
        $path = self::path();
        $this->store()->put($path, self::stream('hello'), 5, 'text/plain');
        self::assertSame('hello', file_get_contents($this->root . '/' . $path));
        self::assertSame([basename($path)], array_values(array_diff(scandir(\dirname($this->root . '/' . $path)), ['.', '..'])));
    }

    public function testAMissingRootFailsTheOperationNotConstruction(): void
    {
        $store = new LocalObjectStore('disk', $this->root . '/nope');
        try {
            $store->exists(self::path());
            self::fail('a missing root was used');
        } catch (SiloKitException $e) {
            self::assertSame(ErrorCode::StorageUnavailable, $e->errorCode);
        }
    }
}
