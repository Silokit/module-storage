<?php

declare(strict_types=1);

namespace SiloKit\Storage\Tests\Doubles;

use SiloKit\Contracts\Database\WorkTransaction;
use SiloKit\Contracts\Error\ErrorCode;
use SiloKit\Contracts\Error\SiloKitException;
use SiloKit\Contracts\Time\Timestamp;
use SiloKit\Storage\ObjectRecords;

/** The records in memory, enforcing what Silo migration 0001 enforces. Restored by Work on rollback. */
final class InMemoryObjectRecords implements ObjectRecords
{
    /** @var array<string, array<string, mixed>> */
    public array $objects = [];
    /** @var array<string, string> */
    public array $reasons = [];
    public array $settings = ['current_store_id' => null, 'size_limit_bytes' => null];
    /** @var array<string, array{request_hash: string, result: array<string, mixed>}> */
    public array $requests = [];

    public function snapshot(): array
    {
        return [$this->objects, $this->reasons, $this->settings, $this->requests];
    }

    public function restore(array $s): void
    {
        [$this->objects, $this->reasons, $this->settings, $this->requests] = $s;
    }

    public function lock(WorkTransaction $tx, string $name): void
    {
    }

    public function byId(WorkTransaction $tx, string $objectId): ?array
    {
        return $this->objects[$objectId] ?? null;
    }

    public function storedByKey(WorkTransaction $tx, string $key): ?array
    {
        foreach ($this->objects as $o) {
            if ($o['key'] === $key && $o['status'] === 'stored') {
                return $o;
            }
        }

        return null;
    }

    public function insert(WorkTransaction $tx, array $object): void
    {
        if ($this->storedByKey($tx, $object['key']) !== null || isset($this->objects[$object['object_id']])) {
            throw new \RuntimeException('unique_violation');
        }
        $this->objects[$object['object_id']] = $object;
    }

    public function markDeleting(WorkTransaction $tx, string $objectId, string $reason): void
    {
        $o = $this->objects[$objectId] ?? null;
        if ($o === null || $o['status'] !== 'stored') {
            throw new SiloKitException(ErrorCode::ConcurrencyConflict, 'The file changed meanwhile.');
        }
        $this->objects[$objectId]['status'] = 'deleting';
        $this->reasons[$objectId] = $reason;
    }

    public function deletionReason(WorkTransaction $tx, string $objectId): ?string
    {
        return $this->reasons[$objectId] ?? null;
    }

    public function markDeleted(WorkTransaction $tx, string $objectId, Timestamp $at): void
    {
        if (($this->objects[$objectId]['status'] ?? null) !== 'deleting') {
            throw new SiloKitException(ErrorCode::ConcurrencyConflict, 'The file changed meanwhile.');
        }
        $this->objects[$objectId]['status'] = 'deleted';
        $this->objects[$objectId]['deleted_at'] = $at->toString();
    }

    public function setRetention(WorkTransaction $tx, string $objectId, Timestamp $retainUntil): void
    {
        $current = $this->objects[$objectId]['retain_until'];
        if ($current !== null && Timestamp::parse($current)->value > $retainUntil->value) {
            throw new \RuntimeException('check_violation: retention is only extended');
        }
        $this->objects[$objectId]['retain_until'] = $retainUntil->toString();
    }

    public function deleting(WorkTransaction $tx, int $limit): array
    {
        return \array_slice(array_values(array_filter($this->objects, static fn (array $o): bool => $o['status'] === 'deleting')), 0, $limit);
    }

    public function settings(WorkTransaction $tx): array
    {
        return $this->settings;
    }

    public function setCurrentStore(WorkTransaction $tx, string $storeId): void
    {
        $this->settings['current_store_id'] = $storeId;
    }

    public function request(WorkTransaction $tx, string $principalId, string $operation, string $keyHash): ?array
    {
        return $this->requests["{$principalId}|{$operation}|{$keyHash}"] ?? null;
    }

    public function saveRequest(WorkTransaction $tx, string $principalId, string $operation, string $keyHash, string $requestHash, array $result): void
    {
        $this->requests["{$principalId}|{$operation}|{$keyHash}"] = ['request_hash' => $requestHash, 'result' => $result];
    }
}
