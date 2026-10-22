<?php

declare(strict_types=1);

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\Clinic;
use App\Models\ClinicalRecord;
use App\Models\Procedure;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

const UNFINISHED_NOW = '2026-07-10 18:00:00';
const UNFINISHED_PRICE = '350.00';

function unfinishedMember(Clinic $clinic, string $role): User
{
    app(PermissionRegistrar::class)->setPermissionsTeamId($clinic->id);

    $user = User::factory()->create(['clinic_id' => $clinic->id, 'is_active' => true]);
    $user->assignRole($role);

    return $user;
}

beforeEach(function (): void {
    Carbon::setTestNow(UNFINISHED_NOW);

    $this->clinic = Clinic::factory()->create(['timezone' => 'America/Sao_Paulo']);
    $this->professional = unfinishedMember($this->clinic, 'professional');
    $this->colleague = unfinishedMember($this->clinic, 'professional');
    $this->client = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
    $this->procedure = Procedure::factory()->create(['clinic_id' => $this->clinic->id]);

    $this->endingAt = fn (User $professional, CarbonImmutable $endsAt, AppointmentStatus $status = AppointmentStatus::InProgress): Appointment => Appointment::factory()->create([
        'clinic_id' => $this->clinic->id,
        'client_id' => $this->client->id,
        'professional_id' => $professional->id,
        'procedure_id' => $this->procedure->id,
        'starts_at' => $endsAt->subHour(),
        'ends_at' => $endsAt,
        'status' => $status,
        'price' => UNFINISHED_PRICE,
    ]);

    $this->hoursAgo = fn (int $hours): CarbonImmutable => CarbonImmutable::parse(UNFINISHED_NOW)->subHours($hours);
});

afterEach(function (): void {
    Carbon::setTestNow();
});

it('recusa a lista a quem não está autenticado e à recepção com os padrões do papel', function (?string $role, int $status, string $code): void {
    if ($role !== null) {
        Passport::actingAs(unfinishedMember($this->clinic, $role));
    }

    $this->getJson('/api/v1/appointments/unfinished')
        ->assertStatus($status)
        ->assertJsonPath('code', $code);
})->with([
    'sem autenticação' => [null, 401, 'UNAUTHENTICATED'],
    'recepção' => ['receptionist', 403, 'FORBIDDEN'],
]);

it('lista só o atendimento em andamento cujo término passou há mais de 60 minutos', function (): void {
    $now = CarbonImmutable::parse(UNFINISHED_NOW);
    $overdue = ($this->endingAt)($this->professional, $now->subMinutes(60)->subSecond());
    ($this->endingAt)($this->professional, $now->subMinutes(60)->addHours(2));
    foreach ([AppointmentStatus::Completed, AppointmentStatus::Confirmed, AppointmentStatus::Pending] as $index => $status) {
        ($this->endingAt)($this->professional, $now->subHours(5 + $index), $status);
    }

    Passport::actingAs($this->professional);

    $this->getJson('/api/v1/appointments/unfinished')
        ->assertOk()
        ->assertJsonPath('data.*.id', [$overdue->id])
        ->assertJsonPath('meta.total', 1);
});

it('deixa fora o atendimento que terminou há exatamente 60 minutos', function (): void {
    ($this->endingAt)($this->professional, CarbonImmutable::parse(UNFINISHED_NOW)->subMinutes(60));

    Passport::actingAs($this->professional);

    $this->getJson('/api/v1/appointments/unfinished')
        ->assertOk()
        ->assertJsonCount(0, 'data')
        ->assertJsonPath('meta.total', 0);
});

it('mostra à profissional sem acesso ao prontuário da clínica só os próprios atendimentos, sem o preço', function (): void {
    $own = ($this->endingAt)($this->professional, ($this->hoursAgo)(3));
    ($this->endingAt)($this->colleague, ($this->hoursAgo)(3));

    Passport::actingAs($this->professional);

    $this->getJson('/api/v1/appointments/unfinished')
        ->assertOk()
        ->assertJsonPath('data.*.id', [$own->id])
        ->assertJsonPath('data.0.price', null)
        ->assertJsonPath('meta.total', 1);
});

it('mostra a quem acessa o prontuário da clínica os atendimentos de todos os profissionais, com profissional e preço', function (string $role): void {
    $own = ($this->endingAt)($this->professional, ($this->hoursAgo)(4));
    $colleagues = ($this->endingAt)($this->colleague, ($this->hoursAgo)(2));

    Passport::actingAs(unfinishedMember($this->clinic, $role));

    $this->getJson('/api/v1/appointments/unfinished')
        ->assertOk()
        ->assertJsonPath('data.*.id', [$own->id, $colleagues->id])
        ->assertJsonPath('data.*.professional.id', [$this->professional->id, $this->colleague->id])
        ->assertJsonPath('data.*.price', [UNFINISHED_PRICE, UNFINISHED_PRICE])
        ->assertJsonPath('meta.total', 2);
})->with(['owner', 'admin']);

it('mantém na lista o atendimento do profissional e do cliente desligados, com o nome de cada um', function (): void {
    $overdue = ($this->endingAt)($this->colleague, ($this->hoursAgo)(2));
    $this->colleague->delete();
    $this->client->delete();

    Passport::actingAs(unfinishedMember($this->clinic, 'owner'));

    $this->getJson('/api/v1/appointments/unfinished')
        ->assertOk()
        ->assertJsonPath('data.*.id', [$overdue->id])
        ->assertJsonPath('data.0.professional', ['id' => $this->colleague->id, 'name' => $this->colleague->name])
        ->assertJsonPath('data.0.client', ['id' => $this->client->id, 'name' => $this->client->name]);
});

it('nunca mostra nem conta atendimento de outra clínica', function (): void {
    $own = ($this->endingAt)($this->professional, ($this->hoursAgo)(3));
    $otherClinic = Clinic::factory()->create();
    Appointment::factory()->create([
        'clinic_id' => $otherClinic->id,
        'client_id' => User::factory()->create(['clinic_id' => $otherClinic->id])->id,
        'professional_id' => unfinishedMember($otherClinic, 'professional')->id,
        'procedure_id' => Procedure::factory()->create(['clinic_id' => $otherClinic->id])->id,
        'starts_at' => ($this->hoursAgo)(4),
        'ends_at' => ($this->hoursAgo)(3),
        'status' => AppointmentStatus::InProgress,
    ]);

    Passport::actingAs(unfinishedMember($this->clinic, 'owner'));

    $this->getJson('/api/v1/appointments/unfinished')
        ->assertOk()
        ->assertJsonPath('data.*.id', [$own->id])
        ->assertJsonPath('meta.total', 1);
});

it('devolve os 50 mais antigos por início e conta no total todos os não finalizados', function (): void {
    $appointments = collect(range(1, 55))->map(
        fn (int $hoursAgo): Appointment => ($this->endingAt)($this->professional, ($this->hoursAgo)(1 + $hoursAgo)),
    );
    $oldestFifty = $appointments->sortBy('starts_at')->take(50)->pluck('id')->values()->all();

    Passport::actingAs($this->professional);

    $this->getJson('/api/v1/appointments/unfinished')
        ->assertOk()
        ->assertJsonPath('data.*.id', $oldestFifty)
        ->assertJsonPath('meta.total', 55);
});

it('tira da lista o atendimento cujo prontuário foi finalizado', function (): void {
    $appointment = ($this->endingAt)($this->professional, ($this->hoursAgo)(3));
    $record = ClinicalRecord::factory()->create([
        'clinic_id' => $this->clinic->id,
        'appointment_id' => $appointment->id,
        'client_id' => $this->client->id,
        'professional_id' => $this->professional->id,
    ]);

    Passport::actingAs($this->professional);

    $this->getJson('/api/v1/appointments/unfinished')->assertJsonPath('meta.total', 1);

    $this->postJson("/api/v1/records/{$record->id}/finalize", ['notes' => 'Evolução da sessão registrada.'])
        ->assertOk();

    $this->getJson('/api/v1/appointments/unfinished')
        ->assertOk()
        ->assertJsonCount(0, 'data')
        ->assertJsonPath('meta.total', 0);
});
