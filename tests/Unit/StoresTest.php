<?php

declare(strict_types=1);

namespace SiloKit\Storage\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SiloKit\Contracts\Error\ContractViolation;
use SiloKit\Contracts\Error\ErrorCode;
use SiloKit\Contracts\Error\SiloKitException;
use SiloKit\Storage\StorageModule;
use SiloKit\Storage\Store\LocalObjectStore;
use SiloKit\Storage\Store\Stores;

/** Store configuration (contracts storage/store) and rule storage.unavailable. */
final class StoresTest extends TestCase
{
    private const S3 = ['store_id' => 'primary', 'provider' => 's3', 'bucket' => 'shop-files', 'region' => 'af-south-1', 'endpoint' => null, 'credentials_ref' => 'vault://storage/primary'];

    public function testTheRegistryNameMatchesTheManifest(): void
    {
        $manifest = json_decode((string) file_get_contents(\dirname(__DIR__, 2) . '/silokit-module.json'), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($manifest['name'], StorageModule::name(), 'Core refuses an extension whose name differs from its manifest');
        $composer = json_decode((string) file_get_contents(\dirname(__DIR__, 2) . '/composer.json'), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(StorageModule::class, $composer['extra']['silokit']['provider']);
    }

    public function testTheContractFixturesAreAcceptedAsConfiguration(): void
    {
        $stores = Stores::fromConfig(['stores' => [self::S3,
            ['store_id' => 'disk', 'provider' => 'local', 'bucket' => null, 'region' => null, 'endpoint' => null, 'credentials_ref' => null],
            ['store_id' => 'archive', 'provider' => 'gcs', 'bucket' => 'shop-archive', 'region' => null, 'endpoint' => null, 'credentials_ref' => 'vault://storage/archive'],
            ['store_id' => 'minio', 'provider' => 's3', 'bucket' => 'shop-files', 'region' => 'af-south-1', 'endpoint' => 'https://files.example.test', 'credentials_ref' => 'vault://storage/minio']]]);
        self::assertTrue($stores->has('primary') && $stores->has('disk') && $stores->has('archive') && $stores->has('minio'));
        self::assertSame(self::S3, $stores->describe('primary'));
    }

    public function testConfigurationThatBreaksTheContractIsRefusedAtBoot(): void
    {
        foreach ([
            'a secret value instead of a reference' => ['credentials_ref' => 'AKIAEXAMPLE/notasecret'],
            'plain http endpoint' => ['endpoint' => 'http://files.example.test'],
            's3 without a region' => ['region' => null],
            'unknown provider' => ['provider' => 'ftp'],
            'unknown field' => ['acl' => 'public-read'],
            'bad store id' => ['store_id' => 'Primary Store'],
            'local with a bucket' => ['provider' => 'local', 'region' => null, 'credentials_ref' => null],
            'gcs with a region' => ['provider' => 'gcs'],
        ] as $why => $change) {
            try {
                Stores::fromConfig(['stores' => [$change + self::S3]]);
                self::fail("accepted: {$why}");
            } catch (ContractViolation) {
                self::addToAssertionCount(1);
            }
        }
        $this->expectException(ContractViolation::class);
        Stores::fromConfig(['stores' => [self::S3, self::S3]]);
    }

    public function testAStoreThatCannotBeUsedFailsOnlyWhenNeeded(): void
    {
        $stores = Stores::fromConfig(['stores' => [self::S3,
            ['store_id' => 'disk', 'provider' => 'local', 'bucket' => null, 'region' => null, 'endpoint' => null, 'credentials_ref' => null]]]);
        foreach (['nowhere' => 'not configured', 'disk' => 'no directory', 'primary' => 'no credentials (and no SDK installed here)'] as $id => $why) {
            try {
                $stores->get($id);
                self::fail($why);
            } catch (SiloKitException $e) {
                self::assertSame(ErrorCode::StorageUnavailable, $e->errorCode, $why);
            }
        }
        $local = Stores::fromConfig(['stores' => [['store_id' => 'disk', 'provider' => 'local', 'bucket' => null, 'region' => null, 'endpoint' => null,
            'credentials_ref' => null]], 'local_roots' => ['disk' => sys_get_temp_dir()]]);
        self::assertInstanceOf(LocalObjectStore::class, $local->get('disk'));
    }
}
