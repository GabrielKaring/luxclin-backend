<?php

declare(strict_types=1);

use App\Models\Clinic;
use App\Models\Room;
use App\Models\User;
use App\Repositories\Contracts\RoomRepositoryInterface;
use App\Rules\UniqueNameInClinic;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Passport\Passport;

uses(RefreshDatabase::class);

it('UniqueNameInClinic não considera registros removidos da clínica', function (): void {
    $clinic = Clinic::factory()->create();
    Passport::actingAs(User::factory()->create(['clinic_id' => $clinic->id, 'is_active' => true]));

    Room::factory()->create(['clinic_id' => $clinic->id, 'name' => 'Sala Removida'])->delete();

    $rule = new UniqueNameInClinic(RoomRepositoryInterface::class);

    $message = null;
    $rule->validate('name', 'Sala Removida', function (string $error) use (&$message): void {
        $message = $error;
    });

    expect($message)->toBeNull();
});
