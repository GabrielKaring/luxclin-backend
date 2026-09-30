<?php

declare(strict_types=1);

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\Clinic;
use App\Models\Procedure;
use App\Models\ProfessionalProfile;
use App\Models\Room;
use App\Models\User;
use App\Repositories\Contracts\AppointmentRepositoryInterface;
use App\Services\Appointment\AppointmentReviewFlagging;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

const DEACTIVATION_REASON_ANA_SOUZA = 'O profissional Ana Souza foi desativado. Remarque com outro profissional ou cancele.';

function deactivationMember(Clinic $clinic, string $role, array $attributes = []): User
{
    app(PermissionRegistrar::class)->setPermissionsTeamId($clinic->id);

    $user = User::factory()->create(['is_active' => true, ...$attributes, 'clinic_id' => $clinic->id]);
    $user->assignRole($role);

    return $user;
}

function deactivationAppointment(User $professional, string $startsAt, AppointmentStatus $status, ?string $reviewReason = null): Appointment
{
    $start = Carbon::parse($startsAt);

    return Appointment::factory()->create([
        'clinic_id' => $professional->clinic_id,
        'professional_id' => $professional->id,
        'client_id' => User::factory()->create(['clinic_id' => $professional->clinic_id])->id,
        'procedure_id' => Procedure::factory()->create(['clinic_id' => $professional->clinic_id])->id,
        'room_id' => Room::factory()->create(['clinic_id' => $professional->clinic_id])->id,
        'starts_at' => $start,
        'ends_at' => $start->copy()->addHour(),
        'status' => $status,
        'review_reason' => $reviewReason,
    ]);
}

function deactivationRow(Appointment $appointment): object
{
    return DB::table('appointments')->where('id', $appointment->id)->first(['status', 'review_reason']);
}

function putProfessionalActivation(User $professional, ?bool $isActive): TestResponse
{
    $payload = [
        'name' => 'Ana Souza',
        'job_title' => 'Esteticista',
        'council_registration' => null,
        'procedure_ids' => [],
    ];

    if ($isActive !== null) {
        $payload['is_active'] = $isActive;
    }

    return test()->putJson("/api/v1/professionals/{$professional->id}", $payload);
}

function putOnlyActivation(User $professional, mixed $isActive): TestResponse
{
    return test()->putJson("/api/v1/professionals/{$professional->id}", ['is_active' => $isActive]);
}

function putUserActivation(User $user, bool $isActive): TestResponse
{
    return test()->putJson("/api/v1/users/{$user->id}", [
        'name' => 'Ana Souza',
        'role' => 'professional',
        'is_active' => $isActive,
    ]);
}

function putUserRole(User $user, string $role, bool $isActive): TestResponse
{
    return test()->putJson("/api/v1/users/{$user->id}", [
        'name' => 'Ana Souza',
        'role' => $role,
        'is_active' => $isActive,
    ]);
}

beforeEach(function (): void {
    Carbon::setTestNow('2026-09-09 12:00:00');
    Notification::fake();

    $this->clinic = Clinic::factory()->create();
    $this->admin = deactivationMember($this->clinic, 'admin');
    $this->professional = deactivationMember($this->clinic, 'professional', ['name' => 'Ana Lima']);
    ProfessionalProfile::factory()->create([
        'user_id' => $this->professional->id,
        'clinic_id' => $this->clinic->id,
        'job_title' => 'Esteticista',
    ]);

    Passport::actingAs($this->admin);
});

describe('desativação do profissional com agendamentos futuros', function (): void {
    it('devolve para pendente os pendentes e confirmados futuros dele, com o motivo levando o nome gravado na mesma chamada', function (): void {
        $confirmed = deactivationAppointment($this->professional, '2026-09-10 13:00:00', AppointmentStatus::Confirmed);
        $pending = deactivationAppointment($this->professional, '2026-09-20 13:00:00', AppointmentStatus::Pending);

        putProfessionalActivation($this->professional, false)
            ->assertOk()
            ->assertJsonPath('data.is_active', false)
            ->assertJsonPath('data.flagged_for_review', 2);

        expect($this->professional->fresh()->is_active)->toBeFalse();

        foreach ([$confirmed, $pending] as $appointment) {
            expect(deactivationRow($appointment))->toEqual((object) [
                'status' => AppointmentStatus::Pending->value,
                'review_reason' => DEACTIVATION_REASON_ANA_SOUZA,
            ]);
        }
    });

    it('não marca o que já começou, o que saiu do aberto nem o que é de outro profissional ou clínica, e conta zero', function (Closure $build, AppointmentStatus $expectedStatus): void {
        $appointment = $build($this);

        $response = putProfessionalActivation($this->professional, false)->assertOk();

        expect($response->json('data.flagged_for_review'))->toBe(0)
            ->and(deactivationRow($appointment))->toEqual((object) ['status' => $expectedStatus->value, 'review_reason' => null]);
    })->with([
        'confirmado que já começou' => [fn ($test) => deactivationAppointment($test->professional, '2026-09-09 11:30:00', AppointmentStatus::Confirmed), AppointmentStatus::Confirmed],
        'futuro cancelado' => [fn ($test) => deactivationAppointment($test->professional, '2026-09-10 13:00:00', AppointmentStatus::Cancelled), AppointmentStatus::Cancelled],
        'futuro concluído' => [fn ($test) => deactivationAppointment($test->professional, '2026-09-10 13:00:00', AppointmentStatus::Completed), AppointmentStatus::Completed],
        'futuro em atendimento' => [fn ($test) => deactivationAppointment($test->professional, '2026-09-10 13:00:00', AppointmentStatus::InProgress), AppointmentStatus::InProgress],
        'futuro com falta' => [fn ($test) => deactivationAppointment($test->professional, '2026-09-10 13:00:00', AppointmentStatus::NoShow), AppointmentStatus::NoShow],
        'futuro confirmado de outro profissional' => [fn ($test) => deactivationAppointment(deactivationMember($test->clinic, 'professional'), '2026-09-10 13:00:00', AppointmentStatus::Confirmed), AppointmentStatus::Confirmed],
        'futuro confirmado de outra clínica' => [fn ($test) => deactivationAppointment(deactivationMember(Clinic::factory()->create(), 'professional'), '2026-09-10 13:00:00', AppointmentStatus::Confirmed), AppointmentStatus::Confirmed],
    ]);

    it('não remarca quando o profissional já estava inativo nem restaura quando é reativado, e não traz a contagem', function (bool $isActive, Closure $put): void {
        $this->professional->forceFill(['is_active' => false])->save();
        $confirmed = deactivationAppointment($this->professional, '2026-09-10 13:00:00', AppointmentStatus::Confirmed);
        $flagged = deactivationAppointment($this->professional, '2026-09-11 13:00:00', AppointmentStatus::Pending, 'O profissional Ana Lima foi desativado. Remarque com outro profissional ou cancele.');

        $put($this->professional, $isActive)
            ->assertOk()
            ->assertJsonPath('data.is_active', $isActive)
            ->assertJsonMissingPath('data.flagged_for_review');

        expect(deactivationRow($confirmed))->toEqual((object) ['status' => AppointmentStatus::Confirmed->value, 'review_reason' => null])
            ->and(deactivationRow($flagged))->toEqual((object) [
                'status' => AppointmentStatus::Pending->value,
                'review_reason' => 'O profissional Ana Lima foi desativado. Remarque com outro profissional ou cancele.',
            ]);
    })->with([
        'desativando de novo' => false,
        'reativando' => true,
    ])->with([
        'corpo completo' => [fn (User $professional, bool $isActive) => putProfessionalActivation($professional, $isActive)],
        'corpo só com o status' => [fn (User $professional, bool $isActive) => putOnlyActivation($professional, $isActive)],
    ]);

    it('desativa pelo corpo só com o status marcando o confirmado futuro e preservando nome, função, registro e vínculos', function (): void {
        DB::table('professional_profiles')->where('user_id', $this->professional->id)->update(['council_registration' => 'CRBM 7']);
        $active = Procedure::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
        $inactive = Procedure::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => false]);
        $this->professional->proceduresAsProfessional()->attach([$active->id, $inactive->id]);
        $confirmed = deactivationAppointment($this->professional, '2026-09-10 13:00:00', AppointmentStatus::Confirmed);

        putOnlyActivation($this->professional, false)
            ->assertOk()
            ->assertJsonPath('data.is_active', false)
            ->assertJsonPath('data.flagged_for_review', 1)
            ->assertJsonPath('data.name', 'Ana Lima')
            ->assertJsonPath('data.job_title', 'Esteticista')
            ->assertJsonPath('data.council_registration', 'CRBM 7')
            ->assertJsonPath('data.procedure_ids', [$active->id]);

        $linked = DB::table('procedure_professional')->where('user_id', $this->professional->id)->pluck('procedure_id')->sort()->values()->all();
        $expected = collect([$active->id, $inactive->id])->sort()->values()->all();

        expect($this->professional->fresh()->is_active)->toBeFalse()
            ->and($this->professional->fresh()->name)->toBe('Ana Lima')
            ->and(DB::table('professional_profiles')->where('user_id', $this->professional->id)->first(['job_title', 'council_registration']))
            ->toEqual((object) ['job_title' => 'Esteticista', 'council_registration' => 'CRBM 7'])
            ->and($linked)->toBe($expected)
            ->and(deactivationRow($confirmed))->toEqual((object) [
                'status' => AppointmentStatus::Pending->value,
                'review_reason' => 'O profissional Ana Lima foi desativado. Remarque com outro profissional ou cancele.',
            ]);
    });

    it('desativa pelo corpo só com o status quem não tem perfil, trazendo a contagem e sem criar perfil', function (): void {
        $withoutProfile = deactivationMember($this->clinic, 'professional', ['name' => 'Bia Rocha']);

        putOnlyActivation($withoutProfile, false)
            ->assertOk()
            ->assertJsonPath('data.is_active', false)
            ->assertJsonPath('data.flagged_for_review', 0)
            ->assertJsonPath('data.job_title', null);

        expect($withoutProfile->fresh()->is_active)->toBeFalse()
            ->and(DB::table('professional_profiles')->where('user_id', $withoutProfile->id)->exists())->toBeFalse();
    });

    it('marca também quando a desativação vem da edição de usuário, sem mudar o payload dela', function (): void {
        $confirmed = deactivationAppointment($this->professional, '2026-09-10 13:00:00', AppointmentStatus::Confirmed);

        putUserActivation($this->professional, false)
            ->assertOk()
            ->assertJsonPath('data.is_active', false)
            ->assertJsonMissingPath('data.flagged_for_review');

        expect(deactivationRow($confirmed))->toEqual((object) [
            'status' => AppointmentStatus::Pending->value,
            'review_reason' => DEACTIVATION_REASON_ANA_SOUZA,
        ]);
    });

    it('desfaz a desativação e as marcações quando a marcação falha no meio', function (Closure $put): void {
        $first = deactivationAppointment($this->professional, '2026-09-10 13:00:00', AppointmentStatus::Confirmed);

        $this->app->instance(AppointmentReviewFlagging::class, new class(app(AppointmentRepositoryInterface::class)) extends AppointmentReviewFlagging
        {
            public function flagForDeactivatedProfessional(User $professional): int
            {
                parent::flagForDeactivatedProfessional($professional);

                throw new RuntimeException('falha depois de marcar');
            }
        });

        $put($this->professional)->assertInternalServerError();

        $fresh = $this->professional->fresh();

        expect($fresh->is_active)->toBeTrue()
            ->and($fresh->name)->toBe('Ana Lima')
            ->and(deactivationRow($first))->toEqual((object) ['status' => AppointmentStatus::Confirmed->value, 'review_reason' => null]);
    })->with([
        'PUT /professionals' => [fn (User $professional) => putProfessionalActivation($professional, false)],
        'PUT /professionals só com o status' => [fn (User $professional) => putOnlyActivation($professional, false)],
        'PUT /users' => [fn (User $professional) => putUserActivation($professional, false)],
    ]);
});

describe('troca de papel na edição de usuário', function (): void {
    it('manda para revisão os pendentes e confirmados futuros de quem ativo deixa de ser profissional, com o nome gravado na mesma chamada', function (string $from, string $to): void {
        if ($from === 'owner') {
            $this->professional->syncRoles(['owner']);
            Passport::actingAs(deactivationMember($this->clinic, 'owner'));
        }

        $confirmed = deactivationAppointment($this->professional, '2026-09-10 13:00:00', AppointmentStatus::Confirmed);
        $pending = deactivationAppointment($this->professional, '2026-09-20 13:00:00', AppointmentStatus::Pending);
        $started = deactivationAppointment($this->professional, '2026-09-09 11:30:00', AppointmentStatus::Confirmed);
        $cancelled = deactivationAppointment($this->professional, '2026-09-10 15:00:00', AppointmentStatus::Cancelled);
        $completed = deactivationAppointment($this->professional, '2026-09-10 17:00:00', AppointmentStatus::Completed);

        putUserRole($this->professional, $to, true)
            ->assertOk()
            ->assertJsonPath('data.roles', [$to])
            ->assertJsonPath('data.is_active', true)
            ->assertJsonMissingPath('data.flagged_for_review');

        foreach ([$confirmed, $pending] as $appointment) {
            expect(deactivationRow($appointment))->toEqual((object) [
                'status' => AppointmentStatus::Pending->value,
                'review_reason' => DEACTIVATION_REASON_ANA_SOUZA,
            ]);
        }

        expect(deactivationRow($started))->toEqual((object) ['status' => AppointmentStatus::Confirmed->value, 'review_reason' => null])
            ->and(deactivationRow($cancelled))->toEqual((object) ['status' => AppointmentStatus::Cancelled->value, 'review_reason' => null])
            ->and(deactivationRow($completed))->toEqual((object) ['status' => AppointmentStatus::Completed->value, 'review_reason' => null]);
    })->with([
        'profissional para admin' => ['professional', 'admin'],
        'profissional para recepcionista' => ['professional', 'receptionist'],
        'owner para admin' => ['owner', 'admin'],
    ]);

    it('não marca quem continua profissional depois da troca', function (string $from, string $to): void {
        Passport::actingAs(deactivationMember($this->clinic, 'owner'));
        $this->professional->syncRoles([$from]);
        $confirmed = deactivationAppointment($this->professional, '2026-09-10 13:00:00', AppointmentStatus::Confirmed);

        putUserRole($this->professional, $to, true)->assertOk()->assertJsonPath('data.roles', [$to]);

        expect(deactivationRow($confirmed))->toEqual((object) ['status' => AppointmentStatus::Confirmed->value, 'review_reason' => null]);
    })->with([
        'profissional mantido' => ['professional', 'professional'],
        'owner mantido' => ['owner', 'owner'],
        'profissional para owner' => ['professional', 'owner'],
        'admin para profissional' => ['admin', 'professional'],
    ]);

    it('marca uma vez só quando desativa e tira o papel na mesma chamada', function (): void {
        $confirmed = deactivationAppointment($this->professional, '2026-09-10 13:00:00', AppointmentStatus::Confirmed);
        $spy = new class(app(AppointmentRepositoryInterface::class)) extends AppointmentReviewFlagging
        {
            public int $calls = 0;

            public function flagForDeactivatedProfessional(User $professional): int
            {
                $this->calls++;

                return parent::flagForDeactivatedProfessional($professional);
            }
        };
        $this->app->instance(AppointmentReviewFlagging::class, $spy);

        putUserRole($this->professional, 'admin', false)->assertOk()->assertJsonPath('data.is_active', false);

        expect($spy->calls)->toBe(1)
            ->and(deactivationRow($confirmed))->toEqual((object) [
                'status' => AppointmentStatus::Pending->value,
                'review_reason' => DEACTIVATION_REASON_ANA_SOUZA,
            ]);
    });

    it('não marca o inativo que perde o papel de profissional', function (bool $isActive): void {
        $this->professional->forceFill(['is_active' => false])->save();
        $confirmed = deactivationAppointment($this->professional, '2026-09-10 13:00:00', AppointmentStatus::Confirmed);

        putUserRole($this->professional, 'admin', $isActive)->assertOk()->assertJsonPath('data.is_active', $isActive);

        expect(deactivationRow($confirmed))->toEqual((object) ['status' => AppointmentStatus::Confirmed->value, 'review_reason' => null]);
    })->with([
        'continuando inativo' => false,
        'reativado na mesma chamada' => true,
    ]);

    it('desfaz nome, papel e marcações quando a marcação da troca de papel falha no meio', function (): void {
        $confirmed = deactivationAppointment($this->professional, '2026-09-10 13:00:00', AppointmentStatus::Confirmed);

        $this->app->instance(AppointmentReviewFlagging::class, new class(app(AppointmentRepositoryInterface::class)) extends AppointmentReviewFlagging
        {
            public function flagForDeactivatedProfessional(User $professional): int
            {
                parent::flagForDeactivatedProfessional($professional);

                throw new RuntimeException('falha depois de marcar');
            }
        });

        putUserRole($this->professional, 'admin', true)->assertInternalServerError();

        app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);
        $fresh = $this->professional->fresh();

        expect($fresh->name)->toBe('Ana Lima')
            ->and($fresh->getRoleNames()->all())->toBe(['professional'])
            ->and(deactivationRow($confirmed))->toEqual((object) ['status' => AppointmentStatus::Confirmed->value, 'review_reason' => null]);
    });
});

describe('profissional inativo na grade da recepção', function (): void {
    it('não oferece horário algum do profissional inativo', function (): void {
        Room::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
        $procedure = Procedure::factory()->create(['clinic_id' => $this->clinic->id, 'duration_minutes' => 60, 'equipment_id' => null]);
        $procedure->professionals()->attach($this->professional->id);

        $query = http_build_query(['professional_id' => $this->professional->id, 'procedure_id' => $procedure->id, 'date' => '2026-09-10']);

        expect($this->getJson("/api/v1/appointments/availability?{$query}")->assertOk()->json('data'))->not->toBeEmpty();

        $this->professional->forceFill(['is_active' => false])->save();

        expect($this->getJson("/api/v1/appointments/availability?{$query}")->assertOk()->json('data'))->toBe([]);
    });
});
