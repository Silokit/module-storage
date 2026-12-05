<?php

declare(strict_types=1);

namespace SiloKit\Storage\Tests\Unit;

use Opis\JsonSchema\Validator;
use PHPUnit\Framework\TestCase;
use SiloKit\Contracts\Audit\AuditResult;
use SiloKit\Contracts\Context\SiloContext;
use SiloKit\Contracts\Error\ErrorCode;
use SiloKit\Contracts\Error\SiloKitException;
use SiloKit\Contracts\Identifier\Id;
use SiloKit\Contracts\Identifier\IdType;
use SiloKit\Contracts\Idempotency\IdempotencyKey;
use SiloKit\Contracts\Storage\StorageKey;
use SiloKit\Contracts\Storage\StorageRules;
use SiloKit\Contracts\Time\Timestamp;
use SiloKit\Storage\Files;
use SiloKit\Storage\Store\Stores;
use SiloKit\Storage\Tests\Doubles\Authorizer;
use SiloKit\Storage\Tests\Doubles\Clock;
use SiloKit\Storage\Tests\Doubles\Contexts;
use SiloKit\Storage\Tests\Doubles\InMemoryObjectRecords;
use SiloKit\Storage\Tests\Doubles\InMemoryObjectStore;
use SiloKit\Storage\Tests\Doubles\Work;

/**
 * Rules storage.* through Files, with Core's unit of work, Policy and the stores replaced by doubles.
 * What the database adds (row-level security, the trigger) is covered by tests/Integration.
 */
final class FilesTest extends TestCase
{
    private const PNG = "\x89PNG\r\n\x1a\n\0\0\0\rIHDR";

    private InMemoryObjectRecords $records;
    private Work $work;
    private Authorizer $auth;
    private Clock $clock;
    private InMemoryObjectStore $primary;
    private InMemoryObjectStore $archive;
    private Files $files;
    private SiloContext $app;

    protected function setUp(): void
    {
        $this->records = new InMemoryObjectRecords();
        $this->work = new Work($this->records);
        $this->auth = new Authorizer();
        $this->clock = new Clock();
        $this->primary = new InMemoryObjectStore('primary', $this->work);
        $this->archive = new InMemoryObjectStore('archive', $this->work);
        $this->files = new Files($this->work, $this->auth, $this->clock, $this->records, Stores::of($this->primary, $this->archive), 'primary', 1000, 5000);
        $this->app = Contexts::service();
    }

    public function testAFileIsStoredAtAPathBuiltFromIdsAndReadBackAfterItsHashCheck(): void
    {
        $object = $this->store('products/prd_1/cover.png', self::PNG . 'pixels');
        self::valid('schemas/storage/object.schema.json', $object);
        self::assertSame(['stored', 'primary', \strlen(self::PNG . 'pixels'), 'sha256:' . hash('sha256', self::PNG . 'pixels')],
            [$object['status'], $object['store_id'], $object['size_bytes'], $object['sha256']]);
        $path = "silos/SILO-SHOP/{$object['object_id']}";
        self::assertSame([$path], array_keys($this->primary->files), 'the key never reaches the provider');
        self::assertSame(self::PNG . 'pixels', stream_get_contents($this->files->read($this->app, self::id($object))));
        self::assertSame($object, $this->files->find($this->app, StorageKey::of('products/prd_1/cover.png')));

        self::assertSame(['StorageObjectStored'], $this->work->eventTypes());
        self::valid('events/StorageObjectStored.v1.schema.json', $this->work->events[0]->data);
        self::assertSame(['WRITE'], array_column($this->work->audit, 'action'), 'writes are audited; plain reads are not');
        self::assertSame(['WRITE', 'READ', 'READ'], array_map(static fn ($r) => $r->action, $this->auth->requests));
        self::assertSame('products/prd_1/cover.png', $this->auth->requests[0]->attributes['key'], 'Policy sees the key and owner');
    }

    public function testTheSameRequestReplaysAndAChangedOneConflicts(): void
    {
        $key = IdempotencyKey::of('storage-test-upload-1');
        $first = $this->files->store($this->app, self::request('a.png'), self::stream(self::PNG), $key);
        $calls = $this->primary->calls;
        self::assertSame($first, $this->files->store($this->app, self::request('a.png'), self::stream(self::PNG), $key));
        self::assertSame($calls, $this->primary->calls, 'a replay never reaches the provider');
        self::assertCount(1, $this->primary->files);
        $this->expectCode(ErrorCode::IdempotencyConflict, fn () => $this->files->store($this->app, self::request('a.png'), self::stream(self::PNG . 'x'), $key));
        self::assertCount(1, $this->primary->files);
    }

    public function testWhatTheServerDecidesIsNeverTakenFromTheCaller(): void
    {
        foreach (['sha256' => 'sha256:' . str_repeat('0', 64), 'size_bytes' => 1, 'store_id' => 'archive', 'status' => 'stored'] as $field => $value) {
            $this->expectCode(ErrorCode::ValidationFailed, fn () => $this->store('a.png', self::PNG, [$field => $value]), $field);
        }
        self::assertSame([], $this->primary->files);
    }

    public function testTypeSizeAndKeyAreCheckedBeforeAnythingIsWritten(): void
    {
        $this->expectCode(ErrorCode::ValidationFailed, fn () => $this->store('a.png', '%PDF-1.7 not an image'), 'bytes are a PDF');
        $this->expectCode(ErrorCode::ValidationFailed, fn () => $this->store('a.txt', self::PNG, ['content_type' => 'text/plain', 'accepted_content_types' => ['text/plain']]), 'a PNG declared as text');
        $this->expectCode(ErrorCode::ValidationFailed, fn () => $this->store('a.png', self::PNG, ['accepted_content_types' => ['image/jpeg']]), 'not accepted');
        $this->expectCode(ErrorCode::ValidationFailed, fn () => $this->store('a.png', self::PNG . str_repeat('x', 1000)), 'over the default limit');
        $this->expectCode(ErrorCode::ValidationFailed, fn () => $this->store('a.png', self::PNG . str_repeat('x', 6000)), 'over the ceiling: never read whole');
        $this->expectCode(ErrorCode::ValidationFailed, fn () => $this->store('../a.png', self::PNG), 'a key is not a path');
        $this->expectCode(ErrorCode::ValidationFailed, fn () => $this->store('a.png', self::PNG, ['retain_until' => '2026-01-01T00:00:00Z']), 'retention in the past');
        self::assertSame([], $this->primary->files);
        self::assertSame(0, $this->primary->calls, 'refused before the provider');

        $this->records->settings['size_limit_bytes'] = 3000;
        self::assertSame('stored', $this->store('big.png', self::PNG . str_repeat('x', 2000))['status'], "the Silo's own limit applies");
    }

    public function testAPolicyDenialWritesNothing(): void
    {
        $this->auth->deny = ['WRITE'];
        $this->expectCode(ErrorCode::PolicyDenied, fn () => $this->store('a.png', self::PNG));
        self::assertSame([[], [], 0], [$this->primary->files, $this->records->objects, $this->primary->calls]);
    }

    public function testAStoreFailureLeavesNoMetadataAndAMetadataFailureLeavesNoContent(): void
    {
        $this->primary->down = true;
        $this->expectCode(ErrorCode::StorageUnavailable, fn () => $this->store('a.png', self::PNG));
        self::assertSame([], $this->records->objects, 'never metadata without content');

        $this->primary->down = false;
        $this->records->objects['obj_01J00000000000000000000001'] = ['key' => 'a.png', 'status' => 'stored', 'retain_until' => '2027-01-01T00:00:00Z']
            + $this->store('other.png', self::PNG);
        $this->records->objects['obj_01J00000000000000000000001']['object_id'] = 'obj_01J00000000000000000000001';
        $before = array_keys($this->primary->files);
        $this->expectCode(ErrorCode::InvalidTransition, fn () => $this->store('a.png', self::PNG), 'a retained file is not replaced');
        self::assertSame($before, array_keys($this->primary->files), 'the content written for the refused metadata is removed');
    }

    public function testWritingAKeyAgainReplacesTheObjectAndDeletesTheOldContent(): void
    {
        $old = $this->store('avatar.png', self::PNG . 'old');
        $new = $this->store('avatar.png', self::PNG . 'new');
        self::assertNotSame($old['object_id'], $new['object_id']);
        self::assertSame('deleted', $this->records->objects[$old['object_id']]['status']);
        self::assertSame(["silos/SILO-SHOP/{$new['object_id']}"], array_keys($this->primary->files));
        self::assertSame($new, $this->files->find($this->app, StorageKey::of('avatar.png')));
        self::assertSame(['StorageObjectStored', 'StorageObjectStored', 'StorageObjectDeleted'], $this->work->eventTypes());
        self::assertSame($old['object_id'], $this->work->events[1]->data['replaces_object_id']);
        self::assertSame('replaced', $this->work->events[2]->data['reason']);
        self::valid('events/StorageObjectDeleted.v1.schema.json', $this->work->events[2]->data);
        $this->expectCode(ErrorCode::ResourceNotFound, fn () => $this->files->read($this->app, self::id($old)));
        self::assertSame('deleted', $this->files->object($this->app, self::id($old))['status'], 'its record stays');
    }

    public function testContentThatNoLongerMatchesItsHashIsRefusedAndAudited(): void
    {
        $object = $this->store('doc.png', self::PNG . 'original');
        $this->primary->tamper("silos/SILO-SHOP/{$object['object_id']}", self::PNG . 'tampered');
        $this->expectCode(ErrorCode::StorageUnavailable, fn () => $this->files->read($this->app, self::id($object)));
        $this->primary->tamper("silos/SILO-SHOP/{$object['object_id']}", self::PNG . 'original and more');
        $this->expectCode(ErrorCode::StorageUnavailable, fn () => $this->files->read($this->app, self::id($object)));
        $refused = array_values(array_filter($this->work->audit, static fn (array $a): bool => $a['result'] === AuditResult::Failed));
        self::assertCount(2, $refused);
        self::assertSame('READ', $refused[0]['action']);
    }

    public function testDeletionRespectsRetentionAndSurvivesAStoreFailure(): void
    {
        $kept = $this->store('evidence.png', self::PNG, ['retain_until' => '2027-01-01T00:00:00Z']);
        $this->expectCode(ErrorCode::InvalidTransition, fn () => $this->files->delete($this->app, self::id($kept), 'Tidy up.', IdempotencyKey::of('storage-test-d-1')));
        $this->clock->set('2027-01-02T00:00:00Z');

        $this->primary->deleteFails = true;
        $deleting = $this->files->delete($this->app, self::id($kept), 'Tidy up.', IdempotencyKey::of('storage-test-d-2'));
        self::assertSame('deleting', $deleting['status'], 'the caller is not failed');
        self::assertSame($deleting, $this->files->delete($this->app, self::id($kept), 'Tidy up.', IdempotencyKey::of('storage-test-d-2')), 'replayed');
        $this->expectCode(ErrorCode::InvalidTransition, fn () => $this->files->delete($this->app, self::id($kept), 'Again.', IdempotencyKey::of('storage-test-d-3')));
        self::assertSame(0, $this->files->retryDeletions($this->app));

        $this->primary->deleteFails = false;
        self::assertSame(1, $this->files->retryDeletions($this->app));
        self::assertSame('deleted', $this->files->object($this->app, self::id($kept))['status']);
        self::assertSame([], $this->primary->files);
        self::assertSame('deleted', end($this->work->events)->data['reason']);
        self::valid('schemas/storage/object.schema.json', $this->files->object($this->app, self::id($kept)));
    }

    public function testRetentionOnlyMovesLater(): void
    {
        $object = $this->store('a.png', self::PNG);
        $id = self::id($object);
        $held = $this->files->extendRetention($this->app, $id, Timestamp::parse('2027-06-01T00:00:00Z'), 'Dispute.', IdempotencyKey::of('storage-test-r-1'));
        self::assertSame('2027-06-01T00:00:00Z', $held['retain_until']);
        $this->expectCode(ErrorCode::ValidationFailed, fn () => $this->files->extendRetention($this->app, $id, Timestamp::parse('2027-01-01T00:00:00Z'), 'Shorter.', IdempotencyKey::of('storage-test-r-2')));
        $this->expectCode(ErrorCode::ValidationFailed, fn () => $this->files->extendRetention($this->app, $id, Timestamp::parse('2026-01-01T00:00:00Z'), 'Past.', IdempotencyKey::of('storage-test-r-3')));
        self::assertSame('2027-06-01T00:00:00Z', $this->files->object($this->app, $id)['retain_until']);
        self::assertContains('RETAIN', array_column($this->work->audit, 'action'));
    }

    public function testChangingTheCurrentStoreMovesOnlyNewWrites(): void
    {
        $before = $this->store('a.png', self::PNG . 'a');
        $this->expectCode(ErrorCode::ValidationFailed, fn () => $this->files->setCurrentStore($this->app, 'nowhere', 'Move.', IdempotencyKey::of('storage-test-s-0')));
        $this->files->setCurrentStore($this->app, 'archive', 'Move to the archive bucket.', IdempotencyKey::of('storage-test-s-1'));
        $after = $this->store('b.png', self::PNG . 'b');
        self::assertSame(['primary', 'archive'], [$before['store_id'], $after['store_id']]);
        self::assertSame(self::PNG . 'a', stream_get_contents($this->files->read($this->app, self::id($before))), 'read from where it was written');
        self::assertCount(1, $this->archive->files);
        $configure = array_values(array_filter($this->work->audit, static fn (array $a): bool => $a['action'] === 'CONFIGURE'));
        self::assertSame([['current_store_id' => 'primary'], ['current_store_id' => 'archive']], [$configure[0]['before'], $configure[0]['after']]);
    }

    public function testAnotherSilosFilesAreNotReachable(): void
    {
        $object = $this->store('a.png', self::PNG);
        $other = Contexts::service('SILO-OTHER');
        $path = StorageRules::path($other->siloId, self::id($object));
        self::assertArrayNotHasKey($path, $this->primary->files, 'the same id in another Silo is another path');
    }

    private function store(string $key, string $bytes, array $override = []): array
    {
        return $this->files->store($this->app, $override + self::request($key), self::stream($bytes), IdempotencyKey::of('storage-test-' . bin2hex(random_bytes(6))));
    }

    private static function request(string $key): array
    {
        return ['key' => $key, 'content_type' => 'image/png', 'accepted_content_types' => ['image/png', 'image/jpeg'],
            'owner_persona_id' => 'psn_01J00000000000000000000001', 'subject_ref' => ['ref_type' => 'product', 'ref_id' => 'prd_1'], 'retain_until' => null];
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

    private function expectCode(ErrorCode $code, callable $call, string $message = ''): void
    {
        try {
            $call();
            self::fail("Expected {$code->value}. {$message}");
        } catch (SiloKitException $e) {
            self::assertSame($code, $e->errorCode, $message . ' ' . $e->getMessage());
        }
    }

    private static function valid(string $schema, array $doc): void
    {
        $dir = getenv('SILOKIT_CONTRACTS_DIR') ?: \dirname(__DIR__, 2) . '/.contracts';
        $v = new Validator();
        $v->resolver()->registerPrefix('https://silokit.local/contracts/', rtrim(str_replace('\\', '/', $dir), '/') . '/');
        $result = $v->validate(json_decode((string) json_encode($doc)), "https://silokit.local/contracts/{$schema}");
        self::assertTrue($result->isValid(), $schema . ' ' . json_encode($doc));
    }
}
