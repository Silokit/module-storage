<?php

declare(strict_types=1);

namespace SiloKit\Storage;

use SiloKit\Contracts\Error\ContractViolation;
use SiloKit\Contracts\Module\Extension;
use SiloKit\Contracts\Module\Provider;
use SiloKit\Contracts\Module\Services;
use SiloKit\Contracts\Storage\FileStorage;
use SiloKit\Contracts\Storage\StorageRules;
use SiloKit\Storage\Postgres\PgObjectRecords;
use SiloKit\Storage\Store\Stores;

/**
 * Object storage as an application gets it (D44): `$kit->extension('storage')->files`, booted by Core
 * from silokit.yaml. Every call shares Core's units of work, Policy and Audit.
 *
 * Configuration (the `storage` section): `default_store` (store_id), `stores` (storage/store
 * documents), optional `size_limit_bytes` (default 20 MiB) and `max_size_limit_bytes`; at runtime,
 * `local_roots` and `credentials` (from the environment or a vault, never silokit.yaml). Nothing is
 * connected at boot: a store is built when an operation first needs it.
 */
final class StorageModule implements Provider, Extension
{
    private function __construct(public readonly FileStorage $files, public readonly Stores $stores)
    {
    }

    public static function name(): string
    {
        return 'storage';
    }

    public static function after(): array
    {
        return ['security'];
    }

    public static function boot(Services $services): Extension
    {
        $config = $services->config();
        $default = $config['default_store'] ?? null;
        if (!\is_string($default) || $default === '') {
            throw ContractViolation::validation('storage.default_store names the store new files go to.');
        }
        $stores = Stores::fromConfig($config);
        $limit = $config['size_limit_bytes'] ?? StorageRules::DEFAULT_SIZE_LIMIT;
        $max = $config['max_size_limit_bytes'] ?? 1073741824;
        if (!\is_int($limit) || !\is_int($max)) {
            throw ContractViolation::validation('Storage size limits are whole numbers of bytes.');
        }

        return new self(new Files($services->work(), $services->authorization(), $services->clock(), new PgObjectRecords(), $stores, $default, $limit, $max), $stores);
    }
}
