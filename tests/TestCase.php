<?php

namespace ElgiborSolution\ModuleKit\Tests;

use ElgiborSolution\ModuleKit\ModuleKitServiceProvider;
use Orchestra\Testbench\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function getPackageProviders($app): array
    {
        return [ModuleKitServiceProvider::class];
    }

    protected static function spec(string $name): string
    {
        return __DIR__.'/Fixtures/specs/'.$name;
    }
}
