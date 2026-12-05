<?php

declare(strict_types=1);

namespace SiloKit\Storage\Store;

use SiloKit\Contracts\Error\ErrorCode;
use SiloKit\Contracts\Error\SiloKitException;

/**
 * Every adapter's last check before touching a provider: the path is exactly what StorageRules::path()
 * builds (rule storage.path), so nothing an application names can reach a provider, even through a
 * bug elsewhere.
 *
 * @internal
 */
final class StorePath
{
    private const PATTERN = '#^silos/SILO-[A-Z0-9]+(-[A-Z0-9]+)*/obj_[0-9A-HJKMNP-TV-Z]{26}$#D';

    private function __construct()
    {
    }

    public static function check(string $path): string
    {
        if (\strlen($path) > 128 || preg_match(self::PATTERN, $path) !== 1) {
            throw new SiloKitException(ErrorCode::InternalError, 'Not a storage path.');
        }

        return $path;
    }

    public static function unavailable(string $what, ?\Throwable $previous = null): SiloKitException
    {
        return new SiloKitException(ErrorCode::StorageUnavailable, $what, $previous);
    }
}
