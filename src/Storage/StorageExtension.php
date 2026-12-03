<?php

declare(strict_types=1);

namespace SiloKit\Storage;

use SiloKit\Contracts\Module\Extension;

/**
 * Registry entry for the storage module: `$kit->extension('storage')`.
 * Skeleton only. Its capabilities come after its contracts are drafted in Silokit/contracts.
 */
final class StorageExtension implements Extension
{
    public static function name(): string
    {
        return 'storage';
    }
}
