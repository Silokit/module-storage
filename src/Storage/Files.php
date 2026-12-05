<?php

declare(strict_types=1);

namespace SiloKit\Storage;

use SiloKit\Contracts\Audit\AuditResult;
use SiloKit\Contracts\Context\SiloContext;
use SiloKit\Contracts\Database\SiloWork;
use SiloKit\Contracts\Database\WorkTransaction;
use SiloKit\Contracts\Error\ContractViolation;
use SiloKit\Contracts\Error\ErrorCode;
use SiloKit\Contracts\Error\SiloKitException;
use SiloKit\Contracts\Event\EventEnvelope;
use SiloKit\Contracts\Identifier\Id;
use SiloKit\Contracts\Identifier\IdType;
use SiloKit\Contracts\Idempotency\IdempotencyKey;
use SiloKit\Contracts\Idempotency\Scope;
use SiloKit\Contracts\Json\CanonicalJson;
use SiloKit\Contracts\Policy\Authorization;
use SiloKit\Contracts\Policy\PolicyRequest;
use SiloKit\Contracts\Storage\FileStorage;
use SiloKit\Contracts\Storage\StorageKey;
use SiloKit\Contracts\Storage\StorageRules;
use SiloKit\Contracts\Storage\SubjectRef;
use SiloKit\Contracts\Time\Clock;
use SiloKit\Contracts\Time\Timestamp;
use SiloKit\Storage\Store\Stores;

/**
 * A Silo's files (contracts FileStorage; D44; rules storage.*).
 *
 * Provider calls never run inside a unit of work (Core may retry one, and must never repeat a provider
 * call): each operation decides in one unit of work, calls the store outside it, then records the
 * outcome in another. So content is written before its metadata commits, and a failure can leave
 * unreferenced content but never metadata without content (rule storage.write).
 *
 * Policy, on `storage_object`: WRITE, READ, DELETE, RETAIN, with attributes key, content_type,
 * owner_persona_id, subject_ref_type and subject_ref_id; on `storage_store`: CONFIGURE.
 */
final class Files implements FileStorage
{
    private const PRODUCER = 'module-storage';
    private const REQUEST_FIELDS = ['key', 'content_type', 'accepted_content_types', 'owner_persona_id', 'subject_ref', 'retain_until'];

    public function __construct(
        private readonly SiloWork $work,
        private readonly Authorization $authorization,
        private readonly Clock $clock,
        private readonly ObjectRecords $records,
        private readonly Stores $stores,
        private readonly string $defaultStoreId,
        private readonly int $defaultSizeLimit = StorageRules::DEFAULT_SIZE_LIMIT,
        private readonly int $maxSizeLimit = 1073741824,
    ) {
        if ($defaultSizeLimit < 1 || $defaultSizeLimit > $maxSizeLimit) {
            throw new \InvalidArgumentException('The default size limit is between 1 byte and the maximum.');
        }
    }

    public function store(SiloContext $context, array $request, $content, IdempotencyKey $key): array
    {
        $request = self::writeRequest($request);
        if ($request['retain_until'] !== null) {
            StorageRules::extendRetention(null, Timestamp::parse($request['retain_until']), $this->clock->now());
        }
        $spool = Spool::upload($content, $this->maxSizeLimit);
        try {
            $requestHash = CanonicalJson::digest(['request' => $request, 'sha256' => $spool->sha256, 'size_bytes' => $spool->sizeBytes]);
            $attributes = self::attributes($request);

            // 1. Decide: replay, Policy, limits, type, store.
            $plan = $this->work->run($context, function (WorkTransaction $tx) use ($context, $key, $requestHash, $attributes, $request, $spool): array {
                if (($replay = $this->replay($tx, $context, 'storeObject', $key, $requestHash)) !== null) {
                    return ['replay' => $replay];
                }
                $this->authorization->authorize(new PolicyRequest($context, 'WRITE', 'storage_object', null, $attributes), sensitive: true);
                $settings = $this->records->settings($tx);
                $type = StorageRules::checkWrite($request['content_type'], $request['accepted_content_types'], $spool->head, $spool->sizeBytes,
                    $settings['size_limit_bytes'] ?? $this->defaultSizeLimit);
                $storeId = $settings['current_store_id'] ?? $this->defaultStoreId;

                return ['replay' => null, 'store_id' => $storeId, 'object_id' => Id::generate(IdType::StorageObject)->value, 'content_type' => $type];
            });
            if ($plan['replay'] !== null) {
                return $plan['replay'];
            }

            // 2. The content, outside any unit of work.
            $path = StorageRules::path($context->siloId, Id::of(IdType::StorageObject, $plan['object_id']));
            $store = $this->stores->get($plan['store_id']);
            $spool->rewind();
            $store->put($path, $spool->stream, $spool->sizeBytes, $plan['content_type']);
        } finally {
            $spool->close();
        }

        // 3. Record: the object, the replaced one, the audit, the event, the idempotency result.
        try {
            [$object, $replaced] = $this->work->run($context, function (WorkTransaction $tx) use ($context, $key, $requestHash, $request, $plan, $spool): array {
                $this->records->lock($tx, 'storeObject:' . $context->principal->id()->value . ':' . $key->hash());
                if (($replay = $this->replay($tx, $context, 'storeObject', $key, $requestHash)) !== null) {
                    return [$replay, null]; // a concurrent duplicate won; ours is unreferenced
                }
                $this->records->lock($tx, 'key:' . $request['key']);
                $replaced = $this->records->storedByKey($tx, $request['key']);
                if ($replaced !== null) {
                    $this->authorization->authorize(new PolicyRequest($context, 'DELETE', 'storage_object', $replaced['object_id'], self::attributes($replaced)), sensitive: true);
                    StorageRules::delete($replaced['status'], self::ts($replaced['retain_until']), $this->clock->now());
                    $this->records->markDeleting($tx, $replaced['object_id'], 'replaced');
                }
                $object = [
                    'object_id' => $plan['object_id'], 'silo_id' => $context->siloId->value, 'key' => $request['key'],
                    'content_type' => $plan['content_type'], 'size_bytes' => $spool->sizeBytes, 'sha256' => $spool->sha256, 'store_id' => $plan['store_id'],
                    'owner_persona_id' => $request['owner_persona_id'], 'subject_ref' => $request['subject_ref'], 'retain_until' => $request['retain_until'],
                    'status' => 'stored', 'created_at' => $this->clock->now()->toString(), 'deleted_at' => null,
                ];
                $this->records->insert($tx, $object);
                $object = $this->records->byId($tx, $plan['object_id']) ?? $object;
                $tx->audit()->record($context, 'WRITE', 'storage_object', $object['object_id'], AuditResult::Success, null,
                    $replaced === null ? null : ['replaced_object_id' => $replaced['object_id']], self::auditable($object));
                $this->event($tx, $context, 'StorageObjectStored', $object, 1, self::eventData($object) + [
                    'store_id' => $object['store_id'], 'replaces_object_id' => $replaced['object_id'] ?? null]);
                $this->records->saveRequest($tx, $context->principal->id()->value, 'storeObject', $key->hash(), $requestHash, $object);

                return [$object, $replaced];
            });
        } catch (\Throwable $e) {
            $this->forget($store, $path);

            throw $e;
        }
        if ($object['object_id'] !== $plan['object_id']) {
            $this->forget($store, $path);
        }
        if ($replaced !== null) {
            $this->remove($context, $replaced, 'replaced');
        }

        return $object;
    }

    public function find(SiloContext $context, StorageKey $key): ?array
    {
        return $this->work->run($context, function (WorkTransaction $tx) use ($context, $key): ?array {
            $object = $this->records->storedByKey($tx, $key->value);
            if ($object === null) {
                return null;
            }
            $this->authorization->authorize(new PolicyRequest($context, 'READ', 'storage_object', $object['object_id'], self::attributes($object)));

            return $object;
        });
    }

    public function object(SiloContext $context, Id $objectId): array
    {
        return $this->work->run($context, fn (WorkTransaction $tx): array => $this->readable($tx, $context, $objectId, 'READ', includeGone: true));
    }

    public function read(SiloContext $context, Id $objectId)
    {
        $object = $this->work->run($context, fn (WorkTransaction $tx): array => $this->readable($tx, $context, $objectId, 'READ'));
        $path = StorageRules::path($context->siloId, $objectId);
        $raw = $this->stores->get($object['store_id'])->get($path);
        try {
            $copy = Spool::download($raw, (int) $object['size_bytes']);
        } catch (SiloKitException $e) {
            $this->refusedRead($context, $object, 'Stored content is larger than recorded.');

            throw $e;
        } finally {
            fclose($raw);
        }
        if ($copy->sizeBytes !== (int) $object['size_bytes'] || !hash_equals($object['sha256'], $copy->sha256)) {
            $copy->close();
            $this->refusedRead($context, $object, 'Stored content does not match its SHA-256.');

            throw new SiloKitException(ErrorCode::StorageUnavailable, 'The stored file failed its integrity check.');
        }

        return $copy->stream;
    }

    public function delete(SiloContext $context, Id $objectId, string $reason, IdempotencyKey $key): array
    {
        $reason = self::reason($reason, 2000);
        $requestHash = CanonicalJson::digest(['object_id' => $objectId->value, 'reason' => $reason]);
        $result = $this->work->run($context, function (WorkTransaction $tx) use ($context, $objectId, $reason, $key, $requestHash): array {
            $this->records->lock($tx, 'deleteStorageObject:' . $context->principal->id()->value . ':' . $key->hash());
            if (($replay = $this->replay($tx, $context, 'deleteStorageObject', $key, $requestHash)) !== null) {
                return ['replay' => $replay];
            }
            $object = $this->readable($tx, $context, $objectId, 'DELETE', sensitive: true);
            StorageRules::delete($object['status'], self::ts($object['retain_until']), $this->clock->now());
            $this->records->markDeleting($tx, $object['object_id'], 'deleted');
            $tx->audit()->record($context, 'DELETE', 'storage_object', $object['object_id'], AuditResult::Success, $reason,
                ['status' => 'stored'], ['status' => 'deleting']);
            $deleting = $this->records->byId($tx, $object['object_id']);
            $this->records->saveRequest($tx, $context->principal->id()->value, 'deleteStorageObject', $key->hash(), $requestHash, $deleting);

            return ['replay' => null, 'object' => $deleting];
        });

        return $result['replay'] ?? $this->remove($context, $result['object'], 'deleted');
    }

    public function extendRetention(SiloContext $context, Id $objectId, Timestamp $retainUntil, string $reason, IdempotencyKey $key): array
    {
        $reason = self::reason($reason, 500);
        $requestHash = CanonicalJson::digest(['object_id' => $objectId->value, 'retain_until' => $retainUntil->toString(), 'reason' => $reason]);

        return $this->work->run($context, function (WorkTransaction $tx) use ($context, $objectId, $retainUntil, $reason, $key, $requestHash): array {
            $this->records->lock($tx, 'extendStorageRetention:' . $context->principal->id()->value . ':' . $key->hash());
            if (($replay = $this->replay($tx, $context, 'extendStorageRetention', $key, $requestHash)) !== null) {
                return $replay;
            }
            $object = $this->readable($tx, $context, $objectId, 'RETAIN', sensitive: true);
            if ($object['status'] !== 'stored') {
                throw new SiloKitException(ErrorCode::InvalidTransition, 'Only a stored object is retained.');
            }
            $until = StorageRules::extendRetention(self::ts($object['retain_until']), $retainUntil, $this->clock->now());
            $this->records->setRetention($tx, $object['object_id'], $until);
            $after = $this->records->byId($tx, $object['object_id']);
            $tx->audit()->record($context, 'RETAIN', 'storage_object', $object['object_id'], AuditResult::Success, $reason,
                ['retain_until' => $object['retain_until']], ['retain_until' => $after['retain_until']]);
            $this->records->saveRequest($tx, $context->principal->id()->value, 'extendStorageRetention', $key->hash(), $requestHash, $after);

            return $after;
        });
    }

    public function setCurrentStore(SiloContext $context, string $storeId, string $reason, IdempotencyKey $key): array
    {
        $reason = self::reason($reason, 500);
        $requestHash = CanonicalJson::digest(['store_id' => $storeId, 'reason' => $reason]);

        return $this->work->run($context, function (WorkTransaction $tx) use ($context, $storeId, $reason, $key, $requestHash): array {
            $this->records->lock($tx, 'setCurrentStore:' . $context->principal->id()->value . ':' . $key->hash());
            if (($replay = $this->replay($tx, $context, 'setCurrentStore', $key, $requestHash)) !== null) {
                return $replay;
            }
            $this->authorization->authorize(new PolicyRequest($context, 'CONFIGURE', 'storage_store', $storeId), sensitive: true);
            if (!$this->stores->has($storeId)) {
                throw ContractViolation::validation("Store {$storeId} is not configured in this installation.");
            }
            $before = $this->records->settings($tx)['current_store_id'] ?? $this->defaultStoreId;
            $this->records->setCurrentStore($tx, $storeId);
            $store = $this->stores->describe($storeId);
            $tx->audit()->record($context, 'CONFIGURE', 'storage_store', $storeId, AuditResult::Success, $reason,
                ['current_store_id' => $before], ['current_store_id' => $storeId]);
            $this->records->saveRequest($tx, $context->principal->id()->value, 'setCurrentStore', $key->hash(), $requestHash, $store);

            return $store;
        });
    }

    public function retryDeletions(SiloContext $context, int $limit = 100): int
    {
        if ($limit < 1 || $limit > 1000) {
            throw ContractViolation::validation('Retry 1–1000 deletions at a time.');
        }
        $pending = $this->work->run($context, function (WorkTransaction $tx) use ($context, $limit): array {
            $this->authorization->authorize(new PolicyRequest($context, 'DELETE', 'storage_object', null, ['retry' => true]), sensitive: true);

            return $this->records->deleting($tx, $limit);
        });
        $done = 0;
        foreach ($pending as $object) {
            $done += $this->remove($context, $object, null)['status'] === 'deleted' ? 1 : 0;
        }

        return $done;
    }

    /**
     * Removes the content of a `deleting` object, then records it `deleted` with its event. A provider
     * failure leaves it `deleting` for retryDeletions(); the caller is not failed (rule storage.delete).
     *
     * @param array<string, mixed> $object
     * @return array<string, mixed>
     */
    private function remove(SiloContext $context, array $object, ?string $reason): array
    {
        try {
            $this->stores->get($object['store_id'])->delete(StorageRules::path($context->siloId, Id::of(IdType::StorageObject, $object['object_id'])));
        } catch (SiloKitException $e) {
            if ($e->errorCode !== ErrorCode::StorageUnavailable) {
                throw $e;
            }

            return $object; // still deleting
        }

        return $this->work->run($context, function (WorkTransaction $tx) use ($context, $object, $reason): array {
            $current = $this->records->byId($tx, $object['object_id']);
            if ($current === null || $current['status'] !== 'deleting') {
                return $current ?? $object;
            }
            $reason ??= $this->records->deletionReason($tx, $object['object_id']) ?? 'deleted';
            $this->records->markDeleted($tx, $object['object_id'], $this->clock->now());
            $deleted = $this->records->byId($tx, $object['object_id']);
            $this->event($tx, $context, 'StorageObjectDeleted', $deleted, 2, self::eventData($deleted) + ['reason' => $reason]);

            return $deleted;
        });
    }

    /** Best effort: content that no metadata refers to. */
    private function forget(\SiloKit\Contracts\Storage\ObjectStore $store, string $path): void
    {
        try {
            $store->delete($path);
        } catch (\Throwable) {
        }
    }

    /** @return array<string, mixed> */
    private function readable(WorkTransaction $tx, SiloContext $context, Id $objectId, string $action, bool $includeGone = false, bool $sensitive = false): array
    {
        if ($objectId->type !== IdType::StorageObject) {
            throw ContractViolation::validation('A storage object id is required.');
        }
        $object = $this->records->byId($tx, $objectId->value);
        if ($object === null || (!$includeGone && $object['status'] === 'deleted')) {
            throw new SiloKitException(ErrorCode::ResourceNotFound, 'No such file in this Silo.');
        }
        $this->authorization->authorize(new PolicyRequest($context, $action, 'storage_object', $object['object_id'], self::attributes($object)), $sensitive);

        return $object;
    }

    private function refusedRead(SiloContext $context, array $object, string $why): void
    {
        $this->work->run($context, static fn (WorkTransaction $tx) => $tx->audit()->record($context, 'READ', 'storage_object', $object['object_id'],
            AuditResult::Failed, $why, null, ['sha256' => $object['sha256'], 'store_id' => $object['store_id']]));
    }

    /** @return array<string, mixed>|null the stored result for a repeated request */
    private function replay(WorkTransaction $tx, SiloContext $context, string $operation, IdempotencyKey $key, string $requestHash): ?array
    {
        $prior = $this->records->request($tx, $context->principal->id()->value, $operation, $key->hash());
        if ($prior === null) {
            return null;
        }
        if (!hash_equals($prior['request_hash'], $requestHash)) {
            throw new SiloKitException(ErrorCode::IdempotencyConflict, 'This idempotency key was used for a different request.');
        }

        return $prior['result'];
    }

    private function event(WorkTransaction $tx, SiloContext $context, string $type, array $object, int $sequence, array $data): void
    {
        $tx->outbox()->add(new EventEnvelope(Id::generate(IdType::Event), $type, 1, Scope::silo($context->siloId), 'storage_object', $object['object_id'],
            $sequence, $this->clock->now(), self::PRODUCER, $context->correlationId, null, $context->requestId, $data));
    }

    /**
     * Checks a storage/write-request (everything the server decides is refused by the field list).
     *
     * @param array<string, mixed> $r
     * @return array{key: string, content_type: string, accepted_content_types: list<string>, owner_persona_id: ?string, subject_ref: ?array{ref_type: string, ref_id: string}, retain_until: ?string}
     */
    private static function writeRequest(array $r): array
    {
        if (array_diff(array_keys($r), self::REQUEST_FIELDS) !== []) {
            throw ContractViolation::validation('A write request is {key, content_type, accepted_content_types, owner_persona_id, subject_ref, retain_until}; the server decides size, hash and store.');
        }
        $type = static fn (mixed $t): string => \is_string($t) && \strlen($t) <= 127 && preg_match('#^[a-z]+/[a-z0-9.+-]+$#D', $t) === 1 ? $t
            : throw ContractViolation::validation('A content type is a lowercase media type without parameters.');
        $accepted = $r['accepted_content_types'] ?? null;
        if (!\is_array($accepted) || !array_is_list($accepted) || $accepted === [] || \count($accepted) > 20 || \count(array_unique($accepted, SORT_REGULAR)) !== \count($accepted)) {
            throw ContractViolation::validation('accepted_content_types is a list of 1–20 different types.');
        }

        return [
            'key' => StorageKey::of(\is_string($r['key'] ?? null) ? $r['key'] : throw ContractViolation::validation('A key is required.'))->value,
            'content_type' => $type($r['content_type'] ?? null),
            'accepted_content_types' => array_map($type, $accepted),
            'owner_persona_id' => ($r['owner_persona_id'] ?? null) === null ? null
                : Id::of(IdType::Persona, \is_string($r['owner_persona_id']) ? $r['owner_persona_id'] : '')->value,
            'subject_ref' => ($r['subject_ref'] ?? null) === null ? null
                : SubjectRef::fromContract(\is_array($r['subject_ref']) ? $r['subject_ref'] : [])->toContract(),
            'retain_until' => ($r['retain_until'] ?? null) === null ? null
                : Timestamp::parse(\is_string($r['retain_until']) ? $r['retain_until'] : '')->toString(),
        ];
    }

    /** @return array<string, string|null> Policy attributes */
    private static function attributes(array $o): array
    {
        return ['key' => $o['key'], 'content_type' => $o['content_type'], 'owner_persona_id' => $o['owner_persona_id'],
            'subject_ref_type' => $o['subject_ref']['ref_type'] ?? null, 'subject_ref_id' => $o['subject_ref']['ref_id'] ?? null];
    }

    /** @return array<string, mixed> */
    private static function auditable(array $o): array
    {
        return array_intersect_key($o, array_flip(['key', 'content_type', 'size_bytes', 'sha256', 'store_id', 'owner_persona_id', 'subject_ref', 'retain_until']));
    }

    /** @return array<string, mixed> StorageObjectStored/Deleted data, never content */
    private static function eventData(array $o): array
    {
        return ['object_id' => $o['object_id'], 'key' => $o['key'], 'content_type' => $o['content_type'], 'size_bytes' => (int) $o['size_bytes'],
            'sha256' => $o['sha256'], 'subject_ref' => $o['subject_ref']];
    }

    private static function reason(string $reason, int $max): string
    {
        return trim($reason) !== '' && preg_match('/^.{1,' . $max . '}$/Dsu', $reason) === 1 ? $reason
            : throw ContractViolation::validation("A reason is 1–{$max} characters.");
    }

    private static function ts(?string $value): ?Timestamp
    {
        return $value === null ? null : Timestamp::parse($value);
    }
}
