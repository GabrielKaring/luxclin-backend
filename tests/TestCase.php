<?php

declare(strict_types=1);

namespace Tests;

use Database\Factories\AppointmentFactory;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        AppointmentFactory::resetSlots();

        $this->seed(RolesAndPermissionsSeeder::class);
    }
}
