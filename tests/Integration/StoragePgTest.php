<?php

declare(strict_types=1);

namespace SiloKit\Storage\Tests\Integration;

use SiloKit\Contracts\Json\CanonicalJson;
use SiloKit\Contracts\Error\ErrorCode;
use SiloKit\Contracts\Error\SiloKitException;
use SiloKit\Contracts\Identifier\Id;
use SiloKit\Contracts\Identifier\IdType;
use SiloKit\Contracts\Idempotency\IdempotencyKey;
use SiloKit\Contracts\Storage\StorageKey;
use SiloKit\Storage\Files;
use SiloKit\Storage\Postgres\PgObjectRecords;
use SiloKit\Storage\Store\Stores;
use SiloKit\Storage\Tests\Doubles\Authorizer;
use SiloKit\Storage\Tests\Doubles\Contexts;
use SiloKit\Storage\Tests\Doubles\InMemoryObjectStore;

/**
 * Rules storage.* against the real Silo database: row-level security keeps each Silo's files apart,
 * and Silo migration 0001 refuses what Files would never do (edits to content, backward moves,
 * deleting a retained file, shortening retention, two stored objects with one key).
 */
final class StoragePgTest extends PgTestCase
{
    private const PNG = "\x89PNG\r\n\x1a\n\0\0\0\rIHDR";

    private InMemoryObjectStore $store;
    private Files $files;

    protected function setUp(): void
    {
        $this->store = new InMemoryObjectStore('primary');
        $this->files = new Files(self::work(), new Authorizer(), self::$clock, new PgObjectRecords(), Stores::of($this->store), 'primary');
    }

    public function testAFileRoundTripsReplacesAndDeletesThroughTheDatabase(): void
    {
        $app = Contexts::service('SILO-STORE-A');
        $key = IdempotencyKey::of('pg-store-' . bin2hex(random_bytes(8)));
        $first = $this->files->store($app, self::request('avatar.png'), self::stream(self::PNG . 'one'), $key);
        // JSON objects are unordered and jsonb reorders keys: a replay has the same members, in canonical order.
        self::assertSame(CanonicalJson::encode($first), CanonicalJson::encode($this->files->store($app, self::request('avatar.png'), self::stream(self::PNG . 'one'), $key)), 'replayed from storage_requests');
        self::assertSame(self::PNG . 'one', stream_get_contents($this->files->read($app, self::id($first))));

        $second = $this->files->store($app, self::request('avatar.png'), self::stream(self::PNG . 'two'), IdempotencyKey::of('pg-store-' . bin2hex(random_bytes(8))));
        self::assertSame('deleted', $this->files->object($app, self::id($first))['status']);
        self::assertSame($second['object_id'], $this->files->find($app, StorageKey::of('avatar.png'))['object_id']);

        $deleted = $this->files->delete($app, self::id($second), 'Removed by the member.', IdempotencyKey::of('pg-delete-' . bin2hex(random_bytes(8))));
        self::assertSame('deleted', $deleted['status']);
        self::assertNull($this->files->find($app, StorageKey::of('avatar.png')));
        self::assertSame(2, (int) self::$admin->query("SELECT count(*) FROM silokit_outbox_messages WHERE event->>'event_type' = 'StorageObjectDeleted'")->fetchColumn());
    }

    public function testAnotherSiloSeesNothing(): void
    {
        $a = Contexts::service('SILO-STORE-B');
        $object = $this->files->store($a, self::request('private.png'), self::stream(self::PNG), IdempotencyKey::of('pg-iso-' . bin2hex(random_bytes(8))));
        $other = Contexts::service('SILO-STORE-C');
        self::assertNull($this->files->find($other, StorageKey::of('private.png')));
        try {
            $this->files->read($other, self::id($object));
            self::fail('read across Silos');
        } catch (SiloKitException $e) {
            self::assertSame(ErrorCode::ResourceNotFound, $e->errorCode);
        }
    }

    public function testTheDatabaseRefusesWhatTheRulesForbid(): void
    {
        $app = Contexts::service('SILO-STORE-D');
        $object = $this->files->store($app, ['retain_until' => '2027-06-01T00:00:00Z'] + self::request('kept.png'), self::stream(self::PNG),
            IdempotencyKey::of('pg-guard-' . bin2hex(random_bytes(8))));
        $id = $object['object_id'];
        foreach (["UPDATE storage_objects SET sha256 = 'sha256:" . str_repeat('0', 64) . "' WHERE object_id = ?",
            "UPDATE storage_objects SET key = 'other.png' WHERE object_id = ?",
            "UPDATE storage_objects SET status = 'deleting', deletion_reason = 'deleted' WHERE object_id = ?",
            "UPDATE storage_objects SET retain_until = '2027-01-01T00:00:00Z' WHERE object_id = ?",
            "UPDATE storage_objects SET retain_until = NULL WHERE object_id = ?",
            "UPDATE storage_objects SET status = 'deleted', deleted_at = now(), deletion_reason = 'deleted' WHERE object_id = ?"] as $sql) {
            try {
                self::$admin->prepare($sql)->execute([$id]);
                self::fail("accepted: {$sql}");
            } catch (\PDOException $e) {
                self::assertSame('23514', $e->getCode(), $sql . ' ' . $e->getMessage());
            }
        }
        try {
            self::$admin->prepare("INSERT INTO storage_objects (silo_id, object_id, key, content_type, size_bytes, sha256, store_id)
                VALUES ('SILO-STORE-D', ?, 'kept.png', 'image/png', 1, ?, 'primary')")
                ->execute([Id::generate(IdType::StorageObject)->value, 'sha256:' . str_repeat('1', 64)]);
            self::fail('two stored objects with one key');
        } catch (\PDOException $e) {
            self::assertSame('23505', $e->getCode());
        }
    }

    private static function request(string $key): array
    {
        return ['key' => $key, 'content_type' => 'image/png', 'accepted_content_types' => ['image/png'], 'owner_persona_id' => null,
            'subject_ref' => null, 'retain_until' => null];
    }

    /** @return resource */
    private static function stream(string $bytes)
    {
        $s = fopen('php://memory', 'w+b');
        fwrite($s, $bytes);
        rewind($s);

        return $s;
    }

    private static function id(array $object): Id
    {
        return Id::of(IdType::StorageObject, $object['object_id']);
    }
}
