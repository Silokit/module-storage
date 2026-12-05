<?php

declare(strict_types=1);

namespace SiloKit\Storage\Tests\Conformance;

use PHPUnit\Framework\TestCase;
use SiloKit\Contracts\Error\ErrorCode;
use SiloKit\Contracts\Error\SiloKitException;
use SiloKit\Contracts\Identifier\Id;
use SiloKit\Contracts\Identifier\IdType;
use SiloKit\Contracts\Identifier\SiloId;
use SiloKit\Contracts\Storage\ObjectStore;
use SiloKit\Contracts\Storage\StorageRules;

/**
 * The canonical adapter conformance suite (SK-ARCH-13 §22.6, D44 S6): every ObjectStore passes it.
 * An adapter for a real provider runs it against a test bucket.
 */
abstract class ObjectStoreConformanceTestCase extends TestCase
{
    abstract protected function store(): ObjectStore;

    public function testContentRoundTripsByteForByte(): void
    {
        $store = $this->store();
        $path = self::path();
        $bytes = random_bytes(70000) . "\0\r\n\x89PNG";
        $store->put($path, self::stream($bytes), \strlen($bytes), 'application/octet-stream');
        self::assertTrue($store->exists($path));
        $read = $store->get($path);
        self::assertSame($bytes, stream_get_contents($read));
        fclose($read);
    }

    public function testAnEmptyFileIsStored(): void
    {
        $store = $this->store();
        $path = self::path();
        $store->put($path, self::stream(''), 0, 'text/plain');
        self::assertSame('', stream_get_contents($store->get($path)));
    }

    public function testAPathIsWrittenOnce(): void
    {
        $store = $this->store();
        $path = self::path();
        $store->put($path, self::stream('first'), 5, 'text/plain');
        $this->expectUnavailable(fn () => $store->put($path, self::stream('second'), 6, 'text/plain'));
        self::assertSame('first', stream_get_contents($store->get($path)));
    }

    public function testAShortWriteIsRefusedAndLeavesNothing(): void
    {
        $store = $this->store();
        $path = self::path();
        $this->expectUnavailable(fn () => $store->put($path, self::stream('abc'), 10, 'text/plain'));
        self::assertFalse($store->exists($path));
    }

    public function testDeleteRemovesAndConverges(): void
    {
        $store = $this->store();
        $path = self::path();
        $store->put($path, self::stream('x'), 1, 'text/plain');
        $store->delete($path);
        self::assertFalse($store->exists($path));
        $store->delete($path); // again: nothing there, still fine
        $this->expectUnavailable(fn () => $store->get($path));
    }

    public function testPathsAreIndependentAcrossSilos(): void
    {
        $store = $this->store();
        $id = Id::generate(IdType::StorageObject);
        $a = StorageRules::path(SiloId::of('SILO-A'), $id);
        $b = StorageRules::path(SiloId::of('SILO-B'), $id);
        $store->put($a, self::stream('a'), 1, 'text/plain');
        self::assertFalse($store->exists($b), 'the same object id in another Silo is another file');
        $this->expectUnavailable(fn () => $store->get($b));
    }

    public function testAnythingButAStoragePathIsRefusedBeforeTheProvider(): void
    {
        $store = $this->store();
        foreach (['../escape', 'silos/SILO-A/../../x', 'products/cover.webp', '/etc/passwd', 'silos/SILO-A/obj_01J00000000000000000000001/x',
            'silos/silo-a/obj_01J00000000000000000000001', 'silos/SILO-A/obj_01J00000000000000000000001.part'] as $bad) {
            foreach ([fn () => $store->exists($bad), fn () => $store->get($bad), fn () => $store->delete($bad),
                fn () => $store->put($bad, self::stream('x'), 1, 'text/plain')] as $call) {
                try {
                    $call();
                    self::fail("accepted {$bad}");
                } catch (SiloKitException $e) {
                    self::assertSame(ErrorCode::InternalError, $e->errorCode, $bad);
                }
            }
        }
    }

    protected static function path(string $silo = 'SILO-SHOP'): string
    {
        return StorageRules::path(SiloId::of($silo), Id::generate(IdType::StorageObject));
    }

    /** @return resource */
    protected static function stream(string $bytes)
    {
        $s = fopen('php://memory', 'w+b');
        fwrite($s, $bytes);
        rewind($s);

        return $s;
    }

    private function expectUnavailable(callable $call): void
    {
        try {
            $call();
            self::fail('Expected STORAGE_UNAVAILABLE.');
        } catch (SiloKitException $e) {
            self::assertSame(ErrorCode::StorageUnavailable, $e->errorCode, $e->getMessage());
        }
    }
}
