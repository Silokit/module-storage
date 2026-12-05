<?php

declare(strict_types=1);

namespace SiloKit\Storage\Store;

use SiloKit\Contracts\Error\ContractViolation;
use SiloKit\Contracts\Storage\ObjectStore;

/**
 * The installation's configured stores (contracts storage/store, D44 S5, S6), built only when an
 * operation needs one: a missing or misconfigured store fails that operation with STORAGE_UNAVAILABLE,
 * never boot (rule storage.unavailable). An object is always read from the store it records.
 *
 * Configuration (the module's `storage` section):
 *   stores:      list of storage/store documents (no secrets: credentials are vault:// references)
 *   local_roots: store_id => directory, for `local` stores (runtime, not a contract document)
 *   credentials: vault reference => secret, from the environment or a vault, never silokit.yaml.
 *                s3: JSON {"key": …, "secret": …}; gcs: the service account key JSON.
 */
final class Stores
{
    /** @var array<string, ObjectStore> */
    private array $built = [];

    /**
     * @param array<string, array<string, mixed>> $documents store_id => storage/store document
     * @param array<string, string> $localRoots
     * @param array<string, string> $credentials
     */
    private function __construct(private readonly array $documents, private readonly array $localRoots, private readonly array $credentials)
    {
    }

    /** @param array<string, mixed> $config */
    public static function fromConfig(array $config): self
    {
        $documents = [];
        foreach ((array) ($config['stores'] ?? []) as $doc) {
            $doc = self::document(\is_array($doc) ? $doc : []);
            if (isset($documents[$doc['store_id']])) {
                throw ContractViolation::validation("Store {$doc['store_id']} is configured twice.");
            }
            $documents[$doc['store_id']] = $doc;
        }
        $strings = static fn (mixed $v): array => \is_array($v) ? array_filter($v, 'is_string') : [];

        return new self($documents, $strings($config['local_roots'] ?? []), $strings($config['credentials'] ?? []));
    }

    /** Stores already built (tests, and applications wiring their own adapters). */
    public static function of(ObjectStore ...$stores): self
    {
        $self = new self([], [], []);
        foreach ($stores as $store) {
            $self->built[$store->storeId()] = $store;
        }

        return $self;
    }

    public function has(string $storeId): bool
    {
        return isset($this->built[$storeId]) || isset($this->documents[$storeId]);
    }

    /** @return array<string, mixed> the store's contract document, or a minimal one for a store built in code */
    public function describe(string $storeId): array
    {
        return $this->documents[$storeId]
            ?? (isset($this->built[$storeId]) ? ['store_id' => $storeId, 'provider' => 'local', 'bucket' => null, 'region' => null, 'endpoint' => null, 'credentials_ref' => null]
                : throw StorePath::unavailable("Store {$storeId} is not configured."));
    }

    public function get(string $storeId): ObjectStore
    {
        return $this->built[$storeId] ??= $this->build($this->documents[$storeId] ?? throw StorePath::unavailable("Store {$storeId} is not configured."));
    }

    /** @param array<string, mixed> $doc */
    private function build(array $doc): ObjectStore
    {
        $id = $doc['store_id'];

        return match ($doc['provider']) {
            'local' => new LocalObjectStore($id, $this->localRoots[$id] ?? throw StorePath::unavailable("Store {$id} has no directory configured.")),
            's3' => S3ObjectStore::connect($id, $doc['bucket'], $doc['region'], $doc['endpoint'], $this->s3Credentials($doc)),
            'gcs' => GcsObjectStore::connect($id, $doc['bucket'], $this->json($doc)),
        };
    }

    /** @return array{key: string, secret: string} */
    private function s3Credentials(array $doc): array
    {
        $c = $this->json($doc);

        return \is_string($c['key'] ?? null) && \is_string($c['secret'] ?? null) ? ['key' => $c['key'], 'secret' => $c['secret']]
            : throw StorePath::unavailable("Store {$doc['store_id']}'s credentials are not {\"key\", \"secret\"}.");
    }

    /** @return array<string, mixed> */
    private function json(array $doc): array
    {
        $secret = $this->credentials[$doc['credentials_ref']] ?? throw StorePath::unavailable("Store {$doc['store_id']}'s credentials are not available.");
        $decoded = json_decode($secret, true);

        return \is_array($decoded) ? $decoded : throw StorePath::unavailable("Store {$doc['store_id']}'s credentials are not JSON.");
    }

    /**
     * Checks a storage/store document as its schema does (no secrets in it, https endpoints, a private
     * bucket name per provider).
     *
     * @param array<string, mixed> $doc
     * @return array<string, mixed>
     */
    private static function document(array $doc): array
    {
        $fields = ['store_id', 'provider', 'bucket', 'region', 'endpoint', 'credentials_ref'];
        $doc += array_fill_keys(array_slice($fields, 2), null);
        $bad = static fn (string $why): ContractViolation => ContractViolation::validation('Store ' . (\is_string($doc['store_id'] ?? null) ? $doc['store_id'] : '?') . ": {$why}");
        if (array_diff(array_keys($doc), $fields) !== [] || !\is_string($doc['store_id'] ?? null) || preg_match('/^[a-z][a-z0-9_-]{1,63}$/D', $doc['store_id']) !== 1) {
            throw $bad('a store is {store_id, provider, bucket, region, endpoint, credentials_ref}.');
        }
        $remote = $doc['provider'] !== 'local';
        match (true) {
            !\in_array($doc['provider'] ?? null, ['local', 's3', 'gcs'], true) => throw $bad('provider is local, s3 or gcs.'),
            !$remote && ($doc['bucket'] ?? $doc['region'] ?? $doc['endpoint'] ?? $doc['credentials_ref']) !== null => throw $bad('a local store has no bucket, region, endpoint or credentials.'),
            $remote && (!\is_string($doc['bucket']) || preg_match('/^[a-z0-9][a-z0-9._-]{1,221}[a-z0-9]$/D', $doc['bucket']) !== 1) => throw $bad('bucket name.'),
            $remote && (!\is_string($doc['credentials_ref']) || preg_match('#^vault://[A-Za-z0-9/_.-]+$#D', $doc['credentials_ref']) !== 1) => throw $bad('credentials are a vault:// reference, never a value.'),
            $doc['provider'] === 's3' && (!\is_string($doc['region']) || preg_match('/^[a-z0-9-]{2,32}$/D', $doc['region']) !== 1) => throw $bad('an s3 store has a region.'),
            $doc['provider'] === 'gcs' && ($doc['region'] !== null || $doc['endpoint'] !== null) => throw $bad('a gcs store has no region or endpoint.'),
            $doc['endpoint'] !== null && (!\is_string($doc['endpoint']) || !str_starts_with($doc['endpoint'], 'https://') || filter_var($doc['endpoint'], FILTER_VALIDATE_URL) === false) => throw $bad('an endpoint is an https URL.'),
            default => null,
        };

        return $doc;
    }
}
