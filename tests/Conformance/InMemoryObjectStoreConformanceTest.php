<?php

declare(strict_types=1);

namespace SiloKit\Storage\Tests\Conformance;

use SiloKit\Contracts\Storage\ObjectStore;
use SiloKit\Storage\Tests\Doubles\InMemoryObjectStore;

/** The double the unit tests rely on behaves like a real adapter. */
final class InMemoryObjectStoreConformanceTest extends ObjectStoreConformanceTestCase
{
    protected function store(): ObjectStore
    {
        return new InMemoryObjectStore();
    }
}
