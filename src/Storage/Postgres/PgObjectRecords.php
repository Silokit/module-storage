<?php

declare(strict_types=1);

namespace SiloKit\Storage\Postgres;

use SiloKit\Contracts\Database\WorkTransaction;
use SiloKit\Contracts\Time\Timestamp;
use SiloKit\Storage\ObjectRecords;

/**
 * Storage metadata in the Silo database (Silo migration 0001), through Core's unit of work: row-level
 * security scopes every statement to the context Silo, and the table's trigger refuses edits to
 * content, backward moves and shortened retention even from code that forgot a check.
 *
 * @internal
 */
final class PgObjectRecords implements ObjectRecords
{
    private const COLUMNS = "object_id, silo_id, key, content_type, size_bytes, sha256, store_id, owner_persona_id, subject_ref_type, subject_ref_id,
        retain_until, status, created_at, deleted_at";

    public function lock(WorkTransaction $tx, string $name): void
    {
        $tx->connection()->prepare("SELECT pg_advisory_xact_lock(hashtextextended('silokit.storage:' || silokit_current_silo() || ':' || :n, 0))")
            ->execute(['n' => $name]);
    }

    public function byId(WorkTransaction $tx, string $objectId): ?array
    {
        return $this->one($tx, 'object_id = :v', $objectId);
    }

    public function storedByKey(WorkTransaction $tx, string $key): ?array
    {
        return $this->one($tx, "key = :v AND status = 'stored'", $key);
    }

    public function insert(WorkTransaction $tx, array $object): void
    {
        $tx->connection()->prepare('INSERT INTO storage_objects (object_id, key, content_type, size_bytes, sha256, store_id, owner_persona_id,
                subject_ref_type, subject_ref_id, retain_until)
            VALUES (:id, :key, :type, :size, :sha, :store, :owner, :ref_type, :ref_id, :retain)')->execute([
            'id' => $object['object_id'], 'key' => $object['key'], 'type' => $object['content_type'], 'size' => $object['size_bytes'],
            'sha' => $object['sha256'], 'store' => $object['store_id'], 'owner' => $object['owner_persona_id'],
            'ref_type' => $object['subject_ref']['ref_type'] ?? null, 'ref_id' => $object['subject_ref']['ref_id'] ?? null,
            'retain' => $object['retain_until'],
        ]);
    }

    public function markDeleting(WorkTransaction $tx, string $objectId, string $reason): void
    {
        $this->update($tx, "UPDATE storage_objects SET status = 'deleting', deletion_reason = :r WHERE object_id = :id AND status = 'stored'",
            ['id' => $objectId, 'r' => $reason]);
    }

    public function deletionReason(WorkTransaction $tx, string $objectId): ?string
    {
        $q = $tx->connection()->prepare('SELECT deletion_reason FROM storage_objects WHERE object_id = :id');
        $q->execute(['id' => $objectId]);
        $reason = $q->fetchColumn();

        return \is_string($reason) ? $reason : null;
    }

    public function markDeleted(WorkTransaction $tx, string $objectId, Timestamp $at): void
    {
        $this->update($tx, "UPDATE storage_objects SET status = 'deleted', deleted_at = :at WHERE object_id = :id AND status = 'deleting'",
            ['id' => $objectId, 'at' => $at->toString()]);
    }

    public function setRetention(WorkTransaction $tx, string $objectId, Timestamp $retainUntil): void
    {
        $this->update($tx, "UPDATE storage_objects SET retain_until = :t WHERE object_id = :id AND status = 'stored'",
            ['id' => $objectId, 't' => $retainUntil->toString()]);
    }

    public function deleting(WorkTransaction $tx, int $limit): array
    {
        $q = $tx->connection()->prepare('SELECT ' . self::COLUMNS . " FROM storage_objects WHERE status = 'deleting' ORDER BY created_at, object_id LIMIT :n");
        $q->bindValue('n', $limit, \PDO::PARAM_INT);
        $q->execute();

        return array_map(self::toContract(...), $q->fetchAll(\PDO::FETCH_ASSOC));
    }

    public function settings(WorkTransaction $tx): array
    {
        $row = $tx->connection()->query('SELECT current_store_id, size_limit_bytes FROM storage_silo_settings')->fetch(\PDO::FETCH_ASSOC) ?: [];

        return ['current_store_id' => $row['current_store_id'] ?? null,
            'size_limit_bytes' => isset($row['size_limit_bytes']) ? (int) $row['size_limit_bytes'] : null];
    }

    public function setCurrentStore(WorkTransaction $tx, string $storeId): void
    {
        $tx->connection()->prepare('INSERT INTO storage_silo_settings (current_store_id) VALUES (:s)
            ON CONFLICT (silo_id) DO UPDATE SET current_store_id = EXCLUDED.current_store_id, updated_at = now()')->execute(['s' => $storeId]);
    }

    public function request(WorkTransaction $tx, string $principalId, string $operation, string $keyHash): ?array
    {
        $q = $tx->connection()->prepare('SELECT request_hash, result::text AS result FROM storage_requests
            WHERE principal_id = :p AND operation = :o AND key_hash = :k');
        $q->execute(['p' => $principalId, 'o' => $operation, 'k' => $keyHash]);
        $row = $q->fetch(\PDO::FETCH_ASSOC);

        return $row === false ? null : ['request_hash' => $row['request_hash'], 'result' => json_decode($row['result'], true, flags: JSON_THROW_ON_ERROR)];
    }

    public function saveRequest(WorkTransaction $tx, string $principalId, string $operation, string $keyHash, string $requestHash, array $result): void
    {
        $tx->connection()->prepare('INSERT INTO storage_requests (principal_id, operation, key_hash, request_hash, result)
            VALUES (:p, :o, :k, :r, :result::jsonb)')->execute([
            'p' => $principalId, 'o' => $operation, 'k' => $keyHash, 'r' => $requestHash,
            'result' => json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        ]);
    }

    /** @return array<string, mixed>|null */
    private function one(WorkTransaction $tx, string $where, string $value): ?array
    {
        $q = $tx->connection()->prepare('SELECT ' . self::COLUMNS . " FROM storage_objects WHERE {$where}");
        $q->execute(['v' => $value]);
        $row = $q->fetch(\PDO::FETCH_ASSOC);

        return $row === false ? null : self::toContract($row);
    }

    /** @param array<string, mixed> $params */
    private function update(WorkTransaction $tx, string $sql, array $params): void
    {
        $u = $tx->connection()->prepare($sql);
        $u->execute($params);
        if ($u->rowCount() !== 1) {
            throw new \SiloKit\Contracts\Error\SiloKitException(\SiloKit\Contracts\Error\ErrorCode::ConcurrencyConflict, 'The file changed meanwhile.');
        }
    }

    /** @param array<string, mixed> $r @return array<string, mixed> contracts storage/object */
    private static function toContract(array $r): array
    {
        $ts = static fn (?string $v): ?string => $v === null ? null : Timestamp::fromDateTime(new \DateTimeImmutable($v))->toString();

        return [
            'object_id' => $r['object_id'], 'silo_id' => $r['silo_id'], 'key' => $r['key'], 'content_type' => $r['content_type'],
            'size_bytes' => (int) $r['size_bytes'], 'sha256' => $r['sha256'], 'store_id' => $r['store_id'], 'owner_persona_id' => $r['owner_persona_id'],
            'subject_ref' => $r['subject_ref_type'] === null ? null : ['ref_type' => $r['subject_ref_type'], 'ref_id' => $r['subject_ref_id']],
            'retain_until' => $ts($r['retain_until']), 'status' => $r['status'], 'created_at' => $ts($r['created_at']), 'deleted_at' => $ts($r['deleted_at']),
        ];
    }
}
