<?php

declare(strict_types=1);

namespace SiloKit\Storage\Tests\Conformance;

use Opis\JsonSchema\Validator;

final class ManifestConformanceTest extends ContractsTestCase
{
    public function testTheModuleManifestIsValidAndLeastPrivilege(): void
    {
        $manifest = json_decode((string) file_get_contents(\dirname(__DIR__, 2) . '/silokit-module.json'));
        $v = new Validator();
        $v->resolver()->registerPrefix('https://silokit.local/contracts/', self::dir() . '/');
        self::assertTrue($v->validate($manifest, 'https://silokit.local/contracts/schemas/module/manifest.schema.json')->isValid());
        self::assertSame('optional', $manifest->class);
        self::assertSame('via_core_repositories', $manifest->permissions->database, 'metadata only through Core units of work');
        self::assertSame(['vault://storage'], $manifest->permissions->secrets, 'store credentials are vault references under vault://storage');
        self::assertSame(['CONFIGURE', 'DELETE', 'READ', 'RETAIN', 'WRITE'], $manifest->permissions->actions);
        self::assertSame(['StorageObjectStored', 'StorageObjectDeleted'], $manifest->events->publishes);
        foreach ($manifest->events->publishes as $event) {
            self::assertFileExists(self::dir() . "/events/{$event}.v1.schema.json");
        }
    }
}
