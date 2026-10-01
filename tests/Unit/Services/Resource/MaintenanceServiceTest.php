<?php

declare(strict_types=1);

use App\Enums\ClinicResourceType;
use App\Models\Clinic;
use App\Models\MaintenanceWindow;
use App\Models\Procedure;
use App\Models\User;
use App\Services\Resource\MaintenanceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;

uses(RefreshDatabase::class);

it('recusa agendar manutenção de procedimento mesmo sem passar pelo request', function (): void {
    $clinic = Clinic::factory()->create();
    $admin = User::factory()->create(['clinic_id' => $clinic->id]);
    $procedure = Procedure::factory()->create(['clinic_id' => $clinic->id]);

    try {
        app(MaintenanceService::class)->schedule($admin, ClinicResourceType::Procedure, [
            'maintainable_id' => $procedure->id,
            'starts_at' => '2026-06-20 08:00:00',
            'ends_at' => '2026-06-20 18:00:00',
        ]);
        $this->fail('Era esperada ValidationException.');
    } catch (ValidationException $e) {
        expect($e->errors())->toBe(['maintainable_type' => ['Recurso inválido. Use room ou equipment.']]);
    }

    expect(MaintenanceWindow::query()->count())->toBe(0);
});
