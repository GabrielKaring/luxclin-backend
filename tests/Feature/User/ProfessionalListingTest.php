<?php

declare(strict_types=1);

use App\Enums\AppointmentStatus;
use App\Enums\ClinicRole;
use App\Enums\ProcedureCategory;
use App\Models\Appointment;
use App\Models\Clinic;
use App\Models\Procedure;
use App\Models\ProfessionalAbsence;
use App\Models\ProfessionalProfile;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Passport;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

function listingMember(Clinic $clinic, string $role, array $attributes = []): User
{
    app(PermissionRegistrar::class)->setPermissionsTeamId($clinic->id);

    $user = User::factory()->create([...$attributes, 'clinic_id' => $clinic->id]);
    $user->assignRole($role);

    return $user;
}

function listingProcedure(Clinic $clinic, User $professional, array $attributes = []): Procedure
{
    $procedure = Procedure::factory()->create([...$attributes, 'clinic_id' => $clinic->id]);
    $professional->proceduresAsProfessional()->attach($procedure->id);

    return $procedure;
}

function listingAbsence(User $professional, string $startsAt, string $endsAt, ?string $reason = null): ProfessionalAbsence
{
    return ProfessionalAbsence::factory()->create([
        'clinic_id' => $professional->clinic_id,
        'user_id' => $professional->id,
        'starts_at' => CarbonImmutable::parse($startsAt, 'UTC'),
        'ends_at' => CarbonImmutable::parse($endsAt, 'UTC'),
        'reason' => $reason,
    ]);
}

function listingAppointment(Clinic $clinic, User $professional, AppointmentStatus $status, string $startsAt): Appointment
{
    $start = CarbonImmutable::parse($startsAt, 'UTC');

    return Appointment::factory()->create([
        'clinic_id' => $clinic->id,
        'professional_id' => $professional->id,
        'client_id' => listingMember($clinic, 'client')->id,
        'procedure_id' => Procedure::factory()->create(['clinic_id' => $clinic->id])->id,
        'status' => $status,
        'starts_at' => $start,
        'ends_at' => $start->addHour(),
    ]);
}

beforeEach(function (): void {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-09-29 12:00:00', 'UTC'));

    $this->clinic = Clinic::factory()->create();
    $this->admin = listingMember($this->clinic, 'admin', ['name' => 'Zeca Admin']);
});

afterEach(function (): void {
    CarbonImmutable::setTestNow();
});

describe('GET /api/v1/professionals — payload', function (): void {
    it('devolve o owner com convite pendente, perfil sem função e sem vínculos, com campos nulos e listas vazias', function (): void {
        $owner = listingMember($this->clinic, 'owner', [
            'name' => 'Olga Dona',
            'email' => 'olga@example.com',
            'is_active' => true,
            'email_verified_at' => null,
        ]);
        ProfessionalProfile::factory()->create([
            'clinic_id' => $this->clinic->id,
            'user_id' => $owner->id,
            'job_title' => null,
            'council_registration' => null,
        ]);

        Passport::actingAs($this->admin);

        $this->getJson('/api/v1/professionals')
            ->assertOk()
            ->assertExactJson(['data' => [[
                'id' => $owner->id,
                'name' => 'Olga Dona',
                'email' => 'olga@example.com',
                'role' => 'owner',
                'is_owner' => true,
                'is_active' => true,
                'pending_activation' => true,
                'job_title' => null,
                'council_registration' => null,
                'specialties' => [],
                'procedure_ids' => [],
                'upcoming_appointments_count' => 0,
                'current_absence' => null,
                'next_absence' => null,
            ]]]);
    });

    it('devolve função e registro do perfil do profissional que já ativou a conta', function (): void {
        $professional = listingMember($this->clinic, 'professional', ['is_active' => false]);
        ProfessionalProfile::factory()->create([
            'clinic_id' => $this->clinic->id,
            'user_id' => $professional->id,
            'job_title' => 'Biomédica esteta',
            'council_registration' => 'CRBM 12345',
        ]);

        Passport::actingAs($this->admin);

        $this->getJson('/api/v1/professionals')
            ->assertOk()
            ->assertJsonPath('data.0.role', 'professional')
            ->assertJsonPath('data.0.is_owner', false)
            ->assertJsonPath('data.0.is_active', false)
            ->assertJsonPath('data.0.pending_activation', false)
            ->assertJsonPath('data.0.job_title', 'Biomédica esteta')
            ->assertJsonPath('data.0.council_registration', 'CRBM 12345');
    });

    it('deriva especialidades e procedimentos só dos vínculos ativos, sem repetir categoria e na ordem das categorias', function (): void {
        $professional = User::factory()->professional($this->clinic)->create();

        $injectable = listingProcedure($this->clinic, $professional, ['name' => 'A Botox', 'category' => ProcedureCategory::Injectable]);
        $facial = listingProcedure($this->clinic, $professional, ['name' => 'B Limpeza', 'category' => ProcedureCategory::Facial]);
        $otherFacial = listingProcedure($this->clinic, $professional, ['name' => 'C Peeling', 'category' => ProcedureCategory::Facial]);
        $uncategorized = listingProcedure($this->clinic, $professional, ['name' => 'D Sem categoria', 'category' => null]);
        listingProcedure($this->clinic, $professional, ['name' => 'E Inativo', 'category' => ProcedureCategory::Body, 'is_active' => false]);
        listingProcedure($this->clinic, $professional, ['name' => 'F Removido', 'category' => ProcedureCategory::Technology])->delete();

        Passport::actingAs($this->admin);

        $item = $this->getJson('/api/v1/professionals')->assertOk()->json('data.0');

        expect($item['specialties'])->toBe([
            ['value' => 'facial', 'label' => 'Facial'],
            ['value' => 'injectable', 'label' => 'Injetáveis'],
        ]);
        expect($item['procedure_ids'])->toEqualCanonicalizing([
            $injectable->id, $facial->id, $otherFacial->id, $uncategorized->id,
        ]);
    });

    it('conta só os agendamentos pendentes ou confirmados que ainda vão começar', function (): void {
        $professional = User::factory()->professional($this->clinic)->create();

        listingAppointment($this->clinic, $professional, AppointmentStatus::Pending, '2026-10-01 09:00:00');
        listingAppointment($this->clinic, $professional, AppointmentStatus::Confirmed, '2026-10-01 11:00:00');
        listingAppointment($this->clinic, $professional, AppointmentStatus::Pending, '2026-09-29 12:00:00');
        listingAppointment($this->clinic, $professional, AppointmentStatus::Confirmed, '2026-09-28 09:00:00');
        foreach ([AppointmentStatus::Cancelled, AppointmentStatus::Completed, AppointmentStatus::InProgress, AppointmentStatus::NoShow] as $i => $status) {
            listingAppointment($this->clinic, $professional, $status, "2026-10-02 0{$i}:00:00");
        }

        Passport::actingAs($this->admin);

        $this->getJson('/api/v1/professionals')
            ->assertOk()
            ->assertJsonPath('data.0.upcoming_appointments_count', 2);
    });

    it('devolve como em curso a ausência que começa agora e como próxima a mais cedo das que ainda não começaram', function (): void {
        $professional = User::factory()->professional($this->clinic)->create(['name' => 'Ana Lima']);
        User::factory()->professional($this->clinic)->create(['name' => 'Bia Sem Ausência']);

        listingAbsence($professional, '2026-09-20 03:00:00', '2026-09-29 12:00:00');
        $current = listingAbsence($professional, '2026-09-29 12:00:00', '2026-09-30 03:00:00', 'Consulta médica');
        listingAbsence($professional, '2026-11-01 03:00:00', '2026-11-05 03:00:00');
        $next = listingAbsence($professional, '2026-10-10 03:00:00', '2026-10-12 03:00:00', 'Férias');

        Passport::actingAs($this->admin);

        $this->getJson('/api/v1/professionals')
            ->assertOk()
            ->assertJsonPath('data.0.current_absence', [
                'id' => $current->id,
                'starts_at' => '2026-09-29T12:00:00.000000Z',
                'ends_at' => '2026-09-30T03:00:00.000000Z',
                'reason' => 'Consulta médica',
            ])
            ->assertJsonPath('data.0.next_absence', [
                'id' => $next->id,
                'starts_at' => '2026-10-10T03:00:00.000000Z',
                'ends_at' => '2026-10-12T03:00:00.000000Z',
                'reason' => 'Férias',
            ])
            ->assertJsonPath('data.1.current_absence', null)
            ->assertJsonPath('data.1.next_absence', null);
    });

    it('devolve o mesmo payload para admin, owner e recepcionista', function (string $role): void {
        $professional = listingMember($this->clinic, 'professional', ['name' => 'Ana Lima']);
        ProfessionalProfile::factory()->create(['clinic_id' => $this->clinic->id, 'user_id' => $professional->id]);
        listingProcedure($this->clinic, $professional, ['category' => ProcedureCategory::Facial]);
        listingAppointment($this->clinic, $professional, AppointmentStatus::Confirmed, '2026-10-01 09:00:00');

        Passport::actingAs($this->admin);
        $expected = $this->getJson('/api/v1/professionals')->assertOk()->json('data');

        Passport::actingAs(listingMember($this->clinic, $role, ['name' => 'Zz Leitor']));
        $actual = collect($this->getJson('/api/v1/professionals')->assertOk()->json('data'))
            ->whereIn('id', array_column($expected, 'id'))
            ->values()
            ->all();

        expect($actual)->toBe($expected);
    })->with(['receptionist']);
});

describe('GET /api/v1/professionals — quem atende', function (): void {
    it('lista com o papel real quem tem perfil profissional, qualquer que seja o papel e inclusive inativo, e deixa de fora quem só tem o papel', function (): void {
        $receptionist = User::factory()->professional($this->clinic, ClinicRole::Receptionist)->create(['is_active' => false]);
        $admin = User::factory()->professional($this->clinic, ClinicRole::Admin)->create(['is_active' => true]);
        listingMember($this->clinic, 'professional', ['is_active' => true]);
        listingMember($this->clinic, 'owner', ['is_active' => true]);

        Passport::actingAs($this->admin);

        $roles = collect($this->getJson('/api/v1/professionals')->assertOk()->json('data'))->pluck('role', 'id')->all();

        expect($roles)->toEqualCanonicalizing([$receptionist->id => 'receptionist', $admin->id => 'admin']);
    });
});

describe('GET /api/v1/professionals — isolamento e consultas', function (): void {
    it('não lista quem só tem perfil em outra clínica nem conta ou deriva dados de outra clínica para quem é listado', function (): void {
        $other = Clinic::factory()->create();
        $professional = User::factory()->professional($this->clinic)->create(['name' => 'Ana Lima']);
        $profiledElsewhere = listingMember($this->clinic, 'professional', ['name' => 'Bia Rocha']);
        ProfessionalProfile::factory()->create(['clinic_id' => $other->id, 'user_id' => $profiledElsewhere->id]);
        listingProcedure($other, $professional, ['category' => ProcedureCategory::Body]);
        listingAppointment($other, $professional, AppointmentStatus::Confirmed, '2026-10-01 09:00:00');

        Passport::actingAs($this->admin);

        $this->getJson('/api/v1/professionals')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $professional->id)
            ->assertJsonPath('data.0.specialties', [])
            ->assertJsonPath('data.0.procedure_ids', [])
            ->assertJsonPath('data.0.upcoming_appointments_count', 0);
    });

    it('mantém o número de consultas constante com o volume de profissionais', function (): void {
        $seed = function (int $count): void {
            foreach (range(1, $count) as $_) {
                $professional = listingMember($this->clinic, 'professional');
                ProfessionalProfile::factory()->create(['clinic_id' => $this->clinic->id, 'user_id' => $professional->id]);
                listingProcedure($this->clinic, $professional, ['category' => ProcedureCategory::Facial]);
                listingAppointment($this->clinic, $professional, AppointmentStatus::Pending, '2026-10-01 09:00:00');
                listingAbsence($professional, '2026-09-29 11:00:00', '2026-09-30 03:00:00');
                listingAbsence($professional, '2026-10-10 03:00:00', '2026-10-12 03:00:00');
            }
        };

        $countQueries = function (): int {
            Passport::actingAs($this->admin);
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->getJson('/api/v1/professionals')->assertOk();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };

        $seed(1);
        $countQueries();
        $withOne = $countQueries();

        $seed(4);
        $withFive = $countQueries();

        expect($withFive)->toBe($withOne);
    });
});

describe('ProfessionalProfile', function (): void {
    it('não é lido por usuário autenticado de outra clínica', function (): void {
        $professional = listingMember($this->clinic, 'professional');
        $profile = ProfessionalProfile::factory()->create(['clinic_id' => $this->clinic->id, 'user_id' => $professional->id]);

        $this->actingAs(listingMember(Clinic::factory()->create(), 'admin'), 'api');

        expect(ProfessionalProfile::query()->find($profile->id))->toBeNull();

        $this->actingAs($this->admin, 'api');

        expect(ProfessionalProfile::query()->find($profile->id)?->id)->toBe($profile->id);
    });

    it('registra a criação no log de atividade', function (): void {
        $professional = listingMember($this->clinic, 'professional');
        $profile = ProfessionalProfile::factory()->create([
            'clinic_id' => $this->clinic->id,
            'user_id' => $professional->id,
            'job_title' => 'Dermatologista',
        ]);

        $activity = Activity::query()
            ->where('subject_type', $profile->getMorphClass())
            ->where('subject_id', $profile->id)
            ->sole();

        expect($activity->event)->toBe('created')
            ->and($activity->properties['attributes']['job_title'])->toBe('Dermatologista');
    });
});
