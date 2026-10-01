<?php

declare(strict_types=1);

use App\Models\Clinic;
use App\Models\ProfessionalAbsence;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Passport\Passport;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

function absenceMember(Clinic $clinic, string $role, array $attributes = []): User
{
    app(PermissionRegistrar::class)->setPermissionsTeamId($clinic->id);

    $user = User::factory()->create([...$attributes, 'clinic_id' => $clinic->id, 'is_active' => true]);
    $user->assignRole($role);

    return $user;
}

function absenceOf(User $professional, string $startsAtUtc, string $endsAtUtc, ?string $reason = null): ProfessionalAbsence
{
    return ProfessionalAbsence::factory()->create([
        'clinic_id' => $professional->clinic_id,
        'user_id' => $professional->id,
        'starts_at' => CarbonImmutable::parse($startsAtUtc, 'UTC'),
        'ends_at' => CarbonImmutable::parse($endsAtUtc, 'UTC'),
        'reason' => $reason,
    ]);
}

function absencePayload(array $overrides = []): array
{
    return [
        'starts_at' => '2026-10-05 08:00:00',
        'ends_at' => '2026-10-05 18:00:00',
        'reason' => 'Férias',
        ...$overrides,
    ];
}

function absenceUri(User $professional, ?string $absenceId = null): string
{
    return "/api/v1/professionals/{$professional->id}/absences".($absenceId === null ? '' : "/{$absenceId}");
}

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-09-29 12:00:00', 'UTC'));

    $this->clinic = Clinic::factory()->create(['timezone' => 'America/Sao_Paulo']);
    $this->admin = absenceMember($this->clinic, 'admin');
    $this->professional = absenceMember($this->clinic, 'professional');
});

describe('GET /api/v1/professionals/{id}/absences', function (): void {
    it('lista só as ausências que ainda não terminaram, pela data de início, no formato ISO', function (): void {
        $later = absenceOf($this->professional, '2026-10-20 03:00:00', '2026-10-25 03:00:00', 'Congresso');
        $current = absenceOf($this->professional, '2026-09-28 03:00:00', '2026-09-30 03:00:00');
        absenceOf($this->professional, '2026-09-20 03:00:00', '2026-09-29 12:00:00');
        absenceOf(absenceMember($this->clinic, 'professional'), '2026-10-01 03:00:00', '2026-10-02 03:00:00');

        Passport::actingAs($this->admin);

        $this->getJson(absenceUri($this->professional))
            ->assertOk()
            ->assertExactJson(['data' => [
                ['id' => $current->id, 'starts_at' => '2026-09-28T03:00:00.000000Z', 'ends_at' => '2026-09-30T03:00:00.000000Z', 'reason' => null],
                ['id' => $later->id, 'starts_at' => '2026-10-20T03:00:00.000000Z', 'ends_at' => '2026-10-25T03:00:00.000000Z', 'reason' => 'Congresso'],
            ]]);
    });
});

describe('POST /api/v1/professionals/{id}/absences', function (): void {
    it('interpreta o período no fuso da clínica e grava em UTC', function (): void {
        Passport::actingAs($this->admin);

        $id = $this->postJson(absenceUri($this->professional), absencePayload())
            ->assertCreated()
            ->assertJsonPath('data.starts_at', '2026-10-05T11:00:00.000000Z')
            ->assertJsonPath('data.ends_at', '2026-10-05T21:00:00.000000Z')
            ->assertJsonPath('data.reason', 'Férias')
            ->json('data.id');

        $absence = ProfessionalAbsence::query()->findOrFail($id);

        expect($absence->user_id)->toBe($this->professional->id)
            ->and($absence->clinic_id)->toBe($this->clinic->id)
            ->and($absence->starts_at->utc()->toDateTimeString())->toBe('2026-10-05 11:00:00');
    });

    it('respeita o offset explícito enviado no período', function (): void {
        Passport::actingAs($this->admin);

        $this->postJson(absenceUri($this->professional), absencePayload([
            'starts_at' => '2026-10-05T08:00:00+00:00',
            'ends_at' => '2026-10-05T18:00:00Z',
        ]))
            ->assertCreated()
            ->assertJsonPath('data.starts_at', '2026-10-05T08:00:00.000000Z')
            ->assertJsonPath('data.ends_at', '2026-10-05T18:00:00.000000Z');
    });

    it('compara o início no fuso da clínica com o fim de offset explícito', function (): void {
        Passport::actingAs($this->admin);

        $this->postJson(absenceUri($this->professional), absencePayload([
            'starts_at' => '2026-10-05 10:00:00',
            'ends_at' => '2026-10-05T13:30:00Z',
        ]))
            ->assertCreated()
            ->assertJsonPath('data.starts_at', '2026-10-05T13:00:00.000000Z')
            ->assertJsonPath('data.ends_at', '2026-10-05T13:30:00.000000Z');
    });

    it('deixa o owner marcar a própria ausência com motivo de 255 caracteres', function (): void {
        $owner = absenceMember($this->clinic, 'owner');

        Passport::actingAs($owner);

        $this->postJson(absenceUri($owner), absencePayload(['reason' => str_repeat('a', 255)]))
            ->assertCreated();

        expect(ProfessionalAbsence::query()->where('user_id', $owner->id)->count())->toBe(1);
    });

    it('recusa com 422 o período inválido sem gravar nada', function (array $overrides, string $field): void {
        Passport::actingAs($this->admin);

        $payload = array_filter(absencePayload($overrides), fn ($value): bool => $value !== null);

        $this->postJson(absenceUri($this->professional), $payload)
            ->assertUnprocessable()
            ->assertJsonPath('code', 'VALIDATION_ERROR')
            ->assertJsonValidationErrors([$field], 'details');

        expect(ProfessionalAbsence::query()->count())->toBe(0);
    })->with([
        'sem início' => [['starts_at' => null], 'starts_at'],
        'sem fim' => [['ends_at' => null], 'ends_at'],
        'início que não é data' => [['starts_at' => 'amanhã cedo'], 'starts_at'],
        'fim que não é data' => [['ends_at' => '2026-13-45'], 'ends_at'],
        'motivo com 256 caracteres' => [['reason' => str_repeat('a', 256)], 'reason'],
        'fim que já passou' => [['starts_at' => '2026-09-28 08:00:00', 'ends_at' => '2026-09-29 08:59:00'], 'ends_at'],
    ]);

    it('recusa com 422 o fim que não fica depois do início, sem gravar nada', function (array $overrides): void {
        Passport::actingAs($this->admin);

        $this->postJson(absenceUri($this->professional), absencePayload($overrides))
            ->assertUnprocessable()
            ->assertJsonPath('code', 'VALIDATION_ERROR')
            ->assertJsonPath('details.ends_at.0', 'O fim da ausência precisa ser depois do início.');

        expect(ProfessionalAbsence::query()->count())->toBe(0);
    })->with([
        'fim igual ao início' => [['ends_at' => '2026-10-05 08:00:00']],
        'fim antes do início' => [['ends_at' => '2026-10-05 07:00:00']],
        'fim com offset antes do início no fuso da clínica' => [['starts_at' => '2026-10-05 10:00:00', 'ends_at' => '2026-10-05T12:00:00Z']],
        'fim com offset igual ao início no fuso da clínica' => [['starts_at' => '2026-10-05 10:00:00', 'ends_at' => '2026-10-05T13:00:00Z']],
    ]);

    it('aceita o início de offset explícito com o fim no fuso da clínica que só fica depois em UTC', function (): void {
        Passport::actingAs($this->admin);

        $id = $this->postJson(absenceUri($this->professional), absencePayload([
            'starts_at' => '2026-10-05T12:00:00Z',
            'ends_at' => '2026-10-05 10:00:00',
        ]))
            ->assertCreated()
            ->json('data.id');

        $absence = ProfessionalAbsence::query()->findOrFail($id);

        expect($absence->starts_at->utc()->toDateTimeString())->toBe('2026-10-05 12:00:00')
            ->and($absence->ends_at->utc()->toDateTimeString())->toBe('2026-10-05 13:00:00');
    });

    it('recusa com 422 a ausência que se sobrepõe a outra do mesmo profissional', function (): void {
        absenceOf($this->professional, '2026-10-05 20:00:00', '2026-10-06 03:00:00');

        Passport::actingAs($this->admin);

        $this->postJson(absenceUri($this->professional), absencePayload())
            ->assertUnprocessable()
            ->assertJsonPath('code', 'VALIDATION_ERROR');

        expect(ProfessionalAbsence::query()->count())->toBe(1);
    });

    it('aceita a ausência que só encosta em outra ou que coincide com a de outro profissional', function (Closure $existing): void {
        $existing($this);

        Passport::actingAs($this->admin);

        $this->postJson(absenceUri($this->professional), absencePayload())->assertCreated();
    })->with([
        'termina quando a outra começa' => [fn ($test) => absenceOf($test->professional, '2026-10-05 21:00:00', '2026-10-06 03:00:00')],
        'começa quando a outra termina' => [fn ($test) => absenceOf($test->professional, '2026-10-05 03:00:00', '2026-10-05 11:00:00')],
        'mesmo período de outro profissional' => [fn ($test) => absenceOf(absenceMember($test->clinic, 'professional'), '2026-10-05 11:00:00', '2026-10-05 21:00:00')],
    ]);
});

describe('PUT e DELETE /api/v1/professionals/{id}/absences/{absence}', function (): void {
    it('altera período e motivo sem contar a própria ausência como sobreposição', function (): void {
        $absence = absenceOf($this->professional, '2026-10-05 11:00:00', '2026-10-05 21:00:00', 'Férias');

        Passport::actingAs($this->admin);

        $this->putJson(absenceUri($this->professional, $absence->id), absencePayload([
            'starts_at' => '2026-10-05 09:00:00',
            'ends_at' => '2026-10-05 19:00:00',
            'reason' => 'Curso',
        ]))
            ->assertOk()
            ->assertJsonPath('data.id', $absence->id)
            ->assertJsonPath('data.starts_at', '2026-10-05T12:00:00.000000Z')
            ->assertJsonPath('data.ends_at', '2026-10-05T22:00:00.000000Z')
            ->assertJsonPath('data.reason', 'Curso');

        expect($absence->fresh()->reason)->toBe('Curso');
    });

    it('recusa com 422 a alteração cujo fim de offset explícito fica antes do início no fuso da clínica', function (): void {
        $absence = absenceOf($this->professional, '2026-10-05 11:00:00', '2026-10-05 21:00:00');

        Passport::actingAs($this->admin);

        $this->putJson(absenceUri($this->professional, $absence->id), absencePayload([
            'starts_at' => '2026-10-05 10:00:00',
            'ends_at' => '2026-10-05T12:00:00Z',
        ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['ends_at'], 'details');

        expect($absence->fresh()->ends_at->utc()->toDateTimeString())->toBe('2026-10-05 21:00:00');
    });

    it('recusa com 422 a alteração que passa a sobrepor outra ausência do profissional', function (): void {
        $absence = absenceOf($this->professional, '2026-10-01 11:00:00', '2026-10-01 21:00:00');
        absenceOf($this->professional, '2026-10-05 20:00:00', '2026-10-06 03:00:00');

        Passport::actingAs($this->admin);

        $this->putJson(absenceUri($this->professional, $absence->id), absencePayload())
            ->assertUnprocessable()
            ->assertJsonPath('code', 'VALIDATION_ERROR');

        expect($absence->fresh()->starts_at->utc()->toDateTimeString())->toBe('2026-10-01 11:00:00');
    });

    it('exclui a ausência com 204 e responde 404 ao excluir de novo', function (): void {
        $absence = absenceOf($this->professional, '2026-10-05 11:00:00', '2026-10-05 21:00:00');

        Passport::actingAs($this->admin);

        $this->deleteJson(absenceUri($this->professional, $absence->id))->assertNoContent();

        expect(ProfessionalAbsence::query()->whereKey($absence->id)->exists())->toBeFalse();

        $this->deleteJson(absenceUri($this->professional, $absence->id))
            ->assertNotFound()
            ->assertJsonPath('code', 'NOT_FOUND');
    });
});

describe('/api/v1/professionals/{id}/absences — acesso', function (): void {
    it('responde 403 a quem não administra a clínica, sem alterar nada', function (string $role, string $method, bool $withAbsence): void {
        $absence = absenceOf($this->professional, '2026-10-05 11:00:00', '2026-10-05 21:00:00', 'Férias');

        Passport::actingAs(absenceMember($this->clinic, $role));

        $this->json($method, absenceUri($this->professional, $withAbsence ? $absence->id : null), absencePayload(['reason' => 'Outro']))
            ->assertForbidden()
            ->assertJsonPath('code', 'FORBIDDEN');

        expect(ProfessionalAbsence::query()->sole()->reason)->toBe('Férias');
    })->with(['receptionist', 'professional', 'client'])->with([
        'listar' => ['get', false],
        'criar' => ['post', false],
        'alterar' => ['put', true],
        'excluir' => ['delete', true],
    ]);

    it('responde 401 sem autenticação', function (string $method, bool $withAbsence): void {
        $absence = absenceOf($this->professional, '2026-10-05 11:00:00', '2026-10-05 21:00:00');

        $this->json($method, absenceUri($this->professional, $withAbsence ? $absence->id : null), absencePayload())
            ->assertUnauthorized()
            ->assertJsonPath('code', 'UNAUTHENTICATED');
    })->with([
        'listar' => ['get', false],
        'criar' => ['post', false],
        'alterar' => ['put', true],
        'excluir' => ['delete', true],
    ]);

    it('responde 404 com o envelope padrão quando o alvo não é profissional da clínica', function (Closure $target, string $method): void {
        $targetId = $target($this);

        Passport::actingAs($this->admin);

        $this->json($method, "/api/v1/professionals/{$targetId}/absences", absencePayload())
            ->assertNotFound()
            ->assertExactJson(['error' => true, 'code' => 'NOT_FOUND', 'message' => 'Recurso não encontrado.']);

        expect(ProfessionalAbsence::query()->withoutGlobalScopes()->count())->toBe(0);
    })->with([
        'profissional de outra clínica' => [fn ($test) => absenceMember(Clinic::factory()->create(), 'professional')->id],
        'recepcionista da clínica' => [fn ($test) => absenceMember($test->clinic, 'receptionist')->id],
        'uuid sem usuário' => [fn ($test) => '5d7c3c7e-0000-4000-8000-000000000000'],
        'id que não é uuid' => [fn ($test) => '123'],
    ])->with(['get', 'post']);

    it('responde 404 com o envelope padrão quando a ausência não é do profissional da rota', function (Closure $target, string $method): void {
        $own = absenceOf($this->professional, '2026-10-20 11:00:00', '2026-10-20 21:00:00', 'Férias');
        $absenceId = $target($this);

        Passport::actingAs($this->admin);

        $this->json($method, absenceUri($this->professional, $absenceId), absencePayload(['reason' => 'Alterado']))
            ->assertNotFound()
            ->assertExactJson(['error' => true, 'code' => 'NOT_FOUND', 'message' => 'Recurso não encontrado.']);

        expect(ProfessionalAbsence::query()->withoutGlobalScopes()->where('reason', 'Alterado')->exists())->toBeFalse()
            ->and($own->fresh()?->reason)->toBe('Férias');
    })->with([
        'ausência de outro profissional da clínica' => [fn ($test) => absenceOf(absenceMember($test->clinic, 'professional'), '2026-10-05 11:00:00', '2026-10-05 21:00:00')->id],
        'ausência de outra clínica' => [fn ($test) => absenceOf(absenceMember(Clinic::factory()->create(), 'professional'), '2026-10-05 11:00:00', '2026-10-05 21:00:00')->id],
        'uuid sem ausência' => [fn ($test) => '5d7c3c7e-0000-4000-8000-000000000000'],
        'id que não é uuid' => [fn ($test) => '123'],
    ])->with(['put', 'delete']);
});

describe('ProfessionalAbsence', function (): void {
    it('não é lida por usuário autenticado de outra clínica', function (): void {
        $absence = absenceOf($this->professional, '2026-10-05 11:00:00', '2026-10-05 21:00:00');

        $this->actingAs(absenceMember(Clinic::factory()->create(), 'admin'), 'api');

        expect(ProfessionalAbsence::query()->find($absence->id))->toBeNull();

        $this->actingAs($this->admin, 'api');

        expect(ProfessionalAbsence::query()->find($absence->id)?->id)->toBe($absence->id);
    });

    it('registra criação, alteração de período e exclusão no log de atividade sem guardar o motivo', function (): void {
        $absence = absenceOf($this->professional, '2026-10-05 11:00:00', '2026-10-05 21:00:00', 'Licença médica');
        $absence->update(['reason' => 'Cirurgia']);
        $absence->update(['ends_at' => CarbonImmutable::parse('2026-10-06 21:00:00', 'UTC')]);
        $absence->delete();

        $activities = Activity::query()
            ->where('subject_type', $absence->getMorphClass())
            ->where('subject_id', $absence->id)
            ->orderBy('id')
            ->get();

        expect($activities->pluck('event')->all())->toBe(['created', 'updated', 'deleted'])
            ->and(array_keys($activities[0]->properties['attributes']))->toEqualCanonicalizing(['clinic_id', 'user_id', 'starts_at', 'ends_at'])
            ->and(array_keys($activities[1]->properties['attributes']))->toBe(['ends_at']);
    });
});
