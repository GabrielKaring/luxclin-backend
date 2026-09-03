<?php

declare(strict_types=1);

use App\Models\Appointment;
use App\Models\Clinic;
use App\Models\Procedure;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

uses(RefreshDatabase::class);

function scheduleAt(Clinic $clinic, User $professional, string $startsAtUtc, int $minutes = 60): Appointment
{
    $start = CarbonImmutable::parse($startsAtUtc, 'UTC');

    return Appointment::factory()->create([
        'clinic_id' => $clinic->id,
        'professional_id' => $professional->id,
        'procedure_id' => Procedure::factory()->create(['clinic_id' => $clinic->id])->id,
        'starts_at' => $start,
        'ends_at' => $start->addMinutes($minutes),
    ]);
}

function scheduleReceptionist(Clinic $clinic): User
{
    app(PermissionRegistrar::class)->setPermissionsTeamId($clinic->id);

    $user = User::factory()->create(['clinic_id' => $clinic->id, 'is_active' => true]);
    $user->assignRole('receptionist');

    return $user;
}

function listedAppointmentIds(User $actor, array $query): array
{
    Passport::actingAs($actor);

    /** @var TestCase $test */
    $test = test();

    return $test->getJson('/api/v1/appointments?'.http_build_query($query))
        ->assertOk()
        ->json('data.*.id');
}

describe('recorte do dia no fuso da clínica', function (): void {
    beforeEach(function (): void {
        $this->clinic = Clinic::factory()->create(['timezone' => 'America/Sao_Paulo']);
        $this->receptionist = scheduleReceptionist($this->clinic);
        $this->professional = User::factory()->create(['clinic_id' => $this->clinic->id]);

        $this->fixtures = [
            'noite do dia anterior no relógio local' => scheduleAt($this->clinic, $this->professional, '2026-07-10 02:00:00', 30),
            'termina exatamente na meia-noite local' => scheduleAt($this->clinic, $this->professional, '2026-07-10 02:30:00', 30),
            'começa exatamente na meia-noite local' => scheduleAt($this->clinic, $this->professional, '2026-07-10 03:00:00'),
            'noite do dia pedido que em UTC já é o dia seguinte' => scheduleAt($this->clinic, $this->professional, '2026-07-11 01:00:00'),
            'começa exatamente na meia-noite local do dia seguinte' => scheduleAt($this->clinic, $this->professional, '2026-07-11 03:00:00'),
        ];
    });

    it('inclui na agenda do dia apenas o que acontece nele pelo relógio da clínica', function (string $fixture, bool $esperado): void {
        $ids = listedAppointmentIds($this->receptionist, ['date' => '2026-07-10']);

        expect(in_array($this->fixtures[$fixture]->id, $ids, true))->toBe($esperado);
    })->with([
        'noite do dia anterior no relógio local' => ['noite do dia anterior no relógio local', false],
        'termina exatamente na meia-noite local' => ['termina exatamente na meia-noite local', false],
        'começa exatamente na meia-noite local' => ['começa exatamente na meia-noite local', true],
        'noite do dia pedido que em UTC já é o dia seguinte' => ['noite do dia pedido que em UTC já é o dia seguinte', true],
        'começa exatamente na meia-noite local do dia seguinte' => ['começa exatamente na meia-noite local do dia seguinte', false],
    ]);

    it('recorta o intervalo de vários dias pelas meia-noites locais das pontas', function (): void {
        $ultimaNoiteDoIntervalo = scheduleAt($this->clinic, $this->professional, '2026-07-17 02:00:00', 30);
        $madrugadaSeguinteAoIntervalo = scheduleAt($this->clinic, $this->professional, '2026-07-17 03:30:00');

        $ids = listedAppointmentIds($this->receptionist, ['date' => '2026-07-10', 'to' => '2026-07-16']);

        expect($ids)->toContain($ultimaNoiteDoIntervalo->id)
            ->not->toContain($madrugadaSeguinteAoIntervalo->id)
            ->not->toContain($this->fixtures['noite do dia anterior no relógio local']->id);
    });

    it('não devolve agendamento de outra clínica dentro da mesma janela', function (): void {
        $outraClinica = Clinic::factory()->create(['timezone' => 'America/Sao_Paulo']);
        $alheio = scheduleAt(
            $outraClinica,
            User::factory()->create(['clinic_id' => $outraClinica->id]),
            '2026-07-10 13:00:00',
        );

        $ids = listedAppointmentIds($this->receptionist, ['date' => '2026-07-10']);

        expect($ids)->not->toContain($alheio->id);
    });
});

it('recorta a mesma data pedida de forma diferente para clínicas em fusos diferentes', function (): void {
    $saoPaulo = Clinic::factory()->create(['timezone' => 'America/Sao_Paulo']);
    $lisboa = Clinic::factory()->create(['timezone' => 'Europe/Lisbon']);

    $madrugada = '2026-07-10 01:00:00';
    $noite = '2026-07-10 23:30:00';

    $agendaSaoPaulo = [
        'madrugada' => scheduleAt($saoPaulo, User::factory()->create(['clinic_id' => $saoPaulo->id]), $madrugada, 30),
        'noite' => scheduleAt($saoPaulo, User::factory()->create(['clinic_id' => $saoPaulo->id]), $noite, 30),
    ];

    $agendaLisboa = [
        'madrugada' => scheduleAt($lisboa, User::factory()->create(['clinic_id' => $lisboa->id]), $madrugada, 30),
        'noite' => scheduleAt($lisboa, User::factory()->create(['clinic_id' => $lisboa->id]), $noite, 30),
    ];

    $idsSaoPaulo = listedAppointmentIds(scheduleReceptionist($saoPaulo), ['date' => '2026-07-10']);
    $idsLisboa = listedAppointmentIds(scheduleReceptionist($lisboa), ['date' => '2026-07-10']);

    expect($idsSaoPaulo)->toBe([$agendaSaoPaulo['noite']->id])
        ->and($idsLisboa)->toBe([$agendaLisboa['madrugada']->id]);
});
