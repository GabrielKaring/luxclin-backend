<?php

declare(strict_types=1);

namespace Tests;

use Database\Factories\AppointmentFactory;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Arr;

abstract class TestCase extends BaseTestCase
{
    /** @var list<class-string> */
    private const DATABASE_TRAITS = [
        DatabaseMigrations::class,
        DatabaseTransactions::class,
        DatabaseTruncation::class,
        RefreshDatabase::class,
    ];

    protected function setUp(): void
    {
        parent::setUp();

        AppointmentFactory::resetSlots();

        if ($this->hasIsolatedDatabase()) {
            $this->seed(RolesAndPermissionsSeeder::class);
        }
    }

    private function hasIsolatedDatabase(): bool
    {
        return Arr::hasAny(
            array_flip(class_uses_recursive(static::class)),
            self::DATABASE_TRAITS
        );
    }
}
