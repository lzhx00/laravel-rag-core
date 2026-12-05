<?php

namespace Lzhx00\RagCore\Tests;

use Lzhx00\RagCore\RagCoreServiceProvider;
use Orchestra\Testbench\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function getPackageProviders($app): array
    {
        return [RagCoreServiceProvider::class];
    }
}
