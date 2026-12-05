<?php

declare(strict_types=1);

namespace SiloKit\Storage;

use SiloKit\Contracts\Database\WorkTransaction;
use SiloKit\Contracts\Time\Timestamp;

/**
 * The module's metadata rows, inside a Core unit of work (`via_core_repositories`). Rows are contracts
 * storage/object documents. Postgres\PgObjectRecords is the implementation; the database enforces the
 * same rules again (Silo migration 0001: one stored object per key, fixed content, forward-only status,
 * retention only extended).
 *
 * @internal
 */
interface ObjectRecords
{
    /** Serializes concurrent work on one name (an idempotency key, a storage key) until the transaction ends. */
    public function lock(WorkTransaction $tx, string $name): void;

    /** @return array<string, mixed>|null */
    public function byId(WorkTransaction $tx, string $objectId): ?array;

    /** The stored object with this key. @return array<string, mixed>|null */
    public function storedByKey(WorkTransaction $tx, string $key): ?array;

    /** @param array<string, mixed> $object a new `stored` object */
    public function insert(WorkTransaction $tx, array $object): void;

    /** stored → deleting. */
    public function markDeleting(WorkTransaction $tx, string $objectId, string $reason): void;

    /** Why a `deleting` or `deleted` object is being removed: deleted, replaced, person_erasure or silo_erasure. */
    public function deletionReason(WorkTransaction $tx, string $objectId): ?string;

    /** deleting → deleted. */
    public function markDeleted(WorkTransaction $tx, string $objectId, Timestamp $at): void;

    public function setRetention(WorkTransaction $tx, string $objectId, Timestamp $retainUntil): void;

    /** @return list<array<string, mixed>> objects left `deleting`, oldest first */
    public function deleting(WorkTransaction $tx, int $limit): array;

    /** @return array{current_store_id: ?string, size_limit_bytes: ?int} */
    public function settings(WorkTransaction $tx): array;

    public function setCurrentStore(WorkTransaction $tx, string $storeId): void;

    /** @return array{request_hash: string, result: array<string, mixed>}|null */
    public function request(WorkTransaction $tx, string $principalId, string $operation, string $keyHash): ?array;

    /** @param array<string, mixed> $result */
    public function saveRequest(WorkTransaction $tx, string $principalId, string $operation, string $keyHash, string $requestHash, array $result): void;
}
