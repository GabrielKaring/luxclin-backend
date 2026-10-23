<?php

declare(strict_types=1);

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\Clinic;
use App\Models\Procedure;
use App\Models\Room;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

const PRICE_VISIBILITY_DAY = '2026-07-10';
const PRICE_VISIBILITY_PRICE = '350.00';

function priceVisibilityMember(Clinic $clinic, string $role, string ...$extraPermissions): User
{
    app(PermissionRegistrar::class)->setPermissionsTeamId($clinic->id);

    $user = User::factory()->create(['clinic_id' => $clinic->id, 'is_active' => true]);
    $user->assignRole($role);

    if ($extraPermissions !== []) {
        $user->givePermissionTo($extraPermissions);
    }

    return $user;
}

beforeEach(function (): void {
    $this->clinic = Clinic::factory()->create(['timezone' => 'America/Sao_Paulo']);
    $this->professional = priceVisibilityMember($this->clinic, 'professional');
    $this->patient = priceVisibilityMember($this->clinic, 'client');

    $startsAt = CarbonImmutable::parse(PRICE_VISIBILITY_DAY.' 10:00', 'America/Sao_Paulo')->utc();

    $this->appointment = Appointment::factory()->create([
        'clinic_id' => $this->clinic->id,
        'client_id' => $this->patient->id,
        'professional_id' => $this->professional->id,
        'procedure_id' => Procedure::factory()->create(['clinic_id' => $this->clinic->id])->id,
        'room_id' => Room::factory()->create(['clinic_id' => $this->clinic->id])->id,
        'starts_at' => $startsAt,
        'ends_at' => $startsAt->addHour(),
        'status' => AppointmentStatus::Pending,
        'price' => PRICE_VISIBILITY_PRICE,
    ]);

    $this->priceFrom = function (string $method, string $path, string $pricePath): mixed {
        $response = $this->json($method, $path)->assertOk();

        expect($response->json())->toHaveKey($pricePath);

        return $response->json($pricePath);
    };
});

$professionalEndpoints = [
    'listagem da agenda' => fn (Appointment $appointment): array => ['GET', '/api/v1/appointments?date='.PRICE_VISIBILITY_DAY, 'data.0.price'],
    'detalhe do agendamento' => fn (Appointment $appointment): array => ['GET', "/api/v1/appointments/{$appointment->id}", 'data.price'],
    'check-in' => fn (Appointment $appointment): array => ['PATCH', "/api/v1/appointments/{$appointment->id}/check-in", 'data.price'],
    'histórico de agendamentos do paciente atendido' => function (Appointment $appointment): array {
        $appointment->update(['status' => AppointmentStatus::Completed]);

        return ['GET', "/api/v1/clients/{$appointment->client_id}/appointments", 'data.0.price'];
    },
];

it('esconde o preço, mantendo a chave nula, da profissional com os padrões do papel', function (Closure $endpoint): void {
    Passport::actingAs($this->professional);

    expect(($this->priceFrom)(...$endpoint($this->appointment)))->toBeNull();
})->with($professionalEndpoints);

it('mostra o preço como decimal à profissional que também vê os relatórios financeiros', function (Closure $endpoint): void {
    $this->professional->givePermissionTo('financial.view-reports');

    Passport::actingAs($this->professional->fresh());

    expect(($this->priceFrom)(...$endpoint($this->appointment)))->toBe(PRICE_VISIBILITY_PRICE);
})->with($professionalEndpoints);

it('mostra o preço como decimal no detalhe do agendamento a quem tem a agenda da clínica', function (string $role): void {
    Passport::actingAs(priceVisibilityMember($this->clinic, $role));

    expect(($this->priceFrom)('GET', "/api/v1/appointments/{$this->appointment->id}", 'data.price'))->toBe(PRICE_VISIBILITY_PRICE);
})->with(['receptionist', 'admin', 'owner']);

it('aplica a mesma regra de preço na resposta da marcação de falta', function (Closure $actor, ?string $expected): void {
    Passport::actingAs($actor->call($this));

    expect(($this->priceFrom)('PATCH', "/api/v1/appointments/{$this->appointment->id}/no-show", 'data.price'))->toBe($expected);
})->with([
    'profissional autorizada a editar a agenda, sem a agenda da clínica' => [
        fn (): User => priceVisibilityMember($this->clinic, 'professional', 'appointments.edit'),
        null,
    ],
    'recepção' => [
        fn (): User => priceVisibilityMember($this->clinic, 'receptionist'),
        PRICE_VISIBILITY_PRICE,
    ],
]);
