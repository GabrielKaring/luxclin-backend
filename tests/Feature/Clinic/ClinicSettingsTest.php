<?php

declare(strict_types=1);

use App\Enums\Weekday;
use App\Models\Clinic;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\WeeklyScheduleFixtures;

uses(RefreshDatabase::class);

const SINGLE_WINDOW_REFUSAL = 'A janela única não é mais aceita: envie o horário de funcionamento por dia em business_hours.';

beforeEach(function (): void {
    $this->clinic = Clinic::factory()->create();

    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);

    $this->admin = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
    $this->admin->assignRole('admin');

    $this->owner = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
    $this->owner->assignRole('owner');
});

// ─── GET /api/v1/clinic/settings — feliz ─────────────────────────────────────

describe('GET /api/v1/clinic/settings', function (): void {
    it('retorna 200 com a configuração da própria clínica para admin, sem a janela única de topo', function (): void {
        Passport::actingAs($this->admin);

        $this->getJson('/api/v1/clinic/settings')
            ->assertOk()
            ->assertJsonPath('data.id', $this->clinic->id)
            ->assertJsonPath('data.timezone', 'America/Sao_Paulo')
            ->assertJsonPath('data.uses_commission', true)
            ->assertJsonPath('data.business_hours.1.opening_time', '08:00')
            ->assertJsonMissingPath('data.opening_time')
            ->assertJsonMissingPath('data.closing_time');
    });

    it('retorna a configuração da clínica do ator, nunca de outra clínica', function (): void {
        Clinic::factory()->create([
            'timezone' => 'America/Manaus',
            'opening_time' => '06:00',
            'closing_time' => '12:00',
        ]);

        Passport::actingAs($this->admin);

        $this->getJson('/api/v1/clinic/settings')
            ->assertOk()
            ->assertJsonPath('data.id', $this->clinic->id)
            ->assertJsonPath('data.timezone', 'America/Sao_Paulo');
    });
});

// ─── PUT /api/v1/clinic/settings — feliz ─────────────────────────────────────

describe('PUT /api/v1/clinic/settings — feliz', function (): void {
    it('admin altera a grade e o fuso → 200, persistido e refletido', function (): void {
        Passport::actingAs($this->admin);

        $this->putJson('/api/v1/clinic/settings', [
            'timezone' => 'America/Manaus',
            'business_hours' => WeeklyScheduleFixtures::grid([], '09:00', '19:00'),
        ])
            ->assertOk()
            ->assertJsonPath('data.id', $this->clinic->id)
            ->assertJsonPath('data.timezone', 'America/Manaus')
            ->assertJsonPath('data.business_hours.1.opening_time', '09:00')
            ->assertJsonPath('data.business_hours.1.closing_time', '19:00')
            ->assertJsonMissingPath('data.opening_time');

        $this->assertDatabaseHas('clinics', [
            'id' => $this->clinic->id,
            'timezone' => 'America/Manaus',
        ]);
    });

    it('PUT sem timezone preserva o fuso atual (não zera)', function (): void {
        $this->clinic->update(['timezone' => 'America/Manaus']);

        Passport::actingAs($this->admin);

        $this->putJson('/api/v1/clinic/settings', [
            'business_hours' => WeeklyScheduleFixtures::grid(),
        ])
            ->assertOk()
            ->assertJsonPath('data.timezone', 'America/Manaus');

        $this->assertDatabaseHas('clinics', [
            'id' => $this->clinic->id,
            'timezone' => 'America/Manaus',
        ]);
    });
});

// ─── PUT — validação 422 VALIDATION_ERROR ───────────────────────────────────

describe('PUT /api/v1/clinic/settings — validação', function (): void {
    it('rejeita timezone IANA inválido com 422 VALIDATION_ERROR', function (): void {
        Passport::actingAs($this->admin);

        $this->putJson('/api/v1/clinic/settings', [
            'timezone' => 'Foo/Bar',
            'business_hours' => WeeklyScheduleFixtures::grid(),
        ])
            ->assertUnprocessable()
            ->assertJsonPath('error', true)
            ->assertJsonPath('code', 'VALIDATION_ERROR')
            ->assertJsonPath('details.timezone', ['O campo fuso horário deve ser um fuso horário válido.']);
    });

    it('rejeita o PUT sem a grade semanal, que é obrigatória', function (): void {
        Passport::actingAs($this->admin);

        $this->putJson('/api/v1/clinic/settings', ['timezone' => 'America/Manaus'])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'VALIDATION_ERROR')
            ->assertJsonPath('details.business_hours', ['O campo grade de funcionamento é obrigatório.']);

        expect($this->clinic->fresh()->timezone)->toBe('America/Sao_Paulo');
    });

    it('recusa a janela única de topo apontando para business_hours, sem gravar nada', function (array $payload, array $refusedFields): void {
        Passport::actingAs($this->admin);

        $response = $this->putJson('/api/v1/clinic/settings', ['timezone' => 'America/Manaus', ...$payload])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'VALIDATION_ERROR');

        foreach ($refusedFields as $field) {
            $response->assertJsonPath("details.{$field}", [SINGLE_WINDOW_REFUSAL]);
        }

        $monday = DB::table('clinic_business_hours')
            ->where('clinic_id', $this->clinic->id)
            ->where('weekday', Weekday::Monday->value)
            ->first();

        expect($monday->opening_time)->toBe('08:00:00')
            ->and($this->clinic->fresh()->timezone)->toBe('America/Sao_Paulo')
            ->and(substr((string) $this->clinic->fresh()->opening_time, 0, 5))->toBe('08:00');
    })->with([
        'com a grade no corpo' => [
            ['opening_time' => '10:00', 'closing_time' => '16:00', 'business_hours' => WeeklyScheduleFixtures::grid([], '10:00', '16:00')],
            ['opening_time', 'closing_time'],
        ],
        'sem a grade' => [
            ['opening_time' => '10:00', 'closing_time' => '16:00'],
            ['opening_time', 'closing_time'],
        ],
        'só a abertura, com a grade' => [
            ['opening_time' => '10:00', 'business_hours' => WeeklyScheduleFixtures::grid([], '10:00', '16:00')],
            ['opening_time'],
        ],
        'abertura nula, com a grade' => [
            ['opening_time' => null, 'business_hours' => WeeklyScheduleFixtures::grid([], '10:00', '16:00')],
            ['opening_time'],
        ],
        'abertura vazia, com a grade' => [
            ['opening_time' => '', 'business_hours' => WeeklyScheduleFixtures::grid([], '10:00', '16:00')],
            ['opening_time'],
        ],
    ]);

    it('recusa a falta da grade e a janela única de topo na mesma resposta', function (): void {
        Passport::actingAs($this->admin);

        $this->putJson('/api/v1/clinic/settings', ['timezone' => 'America/Manaus', 'closing_time' => '16:00'])
            ->assertUnprocessable()
            ->assertJsonPath('details.business_hours', ['O campo grade de funcionamento é obrigatório.'])
            ->assertJsonPath('details.closing_time', [SINGLE_WINDOW_REFUSAL]);

        expect($this->clinic->fresh()->timezone)->toBe('America/Sao_Paulo');
    });
});

// ─── Remuneração por comissão ────────────────────────────────────────────────

describe('Uso de comissão da clínica', function (): void {
    it('nasce ligada e o admin desliga e religa pelo PUT, com o valor persistido e relido', function (): void {
        expect($this->clinic->fresh()->uses_commission)->toBeTrue();

        Passport::actingAs($this->admin);

        $this->putJson('/api/v1/clinic/settings', [
            'business_hours' => WeeklyScheduleFixtures::grid(),
            'uses_commission' => false,
        ])
            ->assertOk()
            ->assertJsonPath('data.uses_commission', false);

        $this->assertDatabaseHas('clinics', [
            'id' => $this->clinic->id,
            'uses_commission' => false,
        ]);

        $this->getJson('/api/v1/clinic/settings')
            ->assertOk()
            ->assertJsonPath('data.uses_commission', false);

        $this->putJson('/api/v1/clinic/settings', [
            'business_hours' => WeeklyScheduleFixtures::grid(),
            'uses_commission' => true,
        ])
            ->assertOk()
            ->assertJsonPath('data.uses_commission', true);

        $this->assertDatabaseHas('clinics', [
            'id' => $this->clinic->id,
            'uses_commission' => true,
        ]);
    });

    it('owner desligando a comissão recebe o valor já normalizado como boolean', function (): void {
        Passport::actingAs($this->owner);

        // `0` é aceito pela regra boolean; o que o contrato promete devolver,
        // em qualquer caso, é `false`.
        $this->putJson('/api/v1/clinic/settings', [
            'business_hours' => WeeklyScheduleFixtures::grid(),
            'uses_commission' => 0,
        ])
            ->assertOk()
            ->assertJsonPath('data.uses_commission', false);
    });

    it('PUT sem a flag preserva a decisão atual da clínica', function (): void {
        $this->clinic->update(['uses_commission' => false]);

        Passport::actingAs($this->admin);

        $this->putJson('/api/v1/clinic/settings', [
            'business_hours' => WeeklyScheduleFixtures::grid(),
        ])
            ->assertOk()
            ->assertJsonPath('data.uses_commission', false);

        $this->assertDatabaseHas('clinics', [
            'id' => $this->clinic->id,
            'uses_commission' => false,
        ]);
    });
});

// ─── Isolamento entre clínicas (tenant/segurança) ────────────────────────────

describe('Isolamento entre clínicas', function (): void {
    it('admin da clínica A só afeta a própria clínica; clínica B permanece intacta', function (): void {
        $clinicB = Clinic::factory()->create([
            'timezone' => 'America/Manaus',
            'opening_time' => '06:00',
            'closing_time' => '12:00',
        ]);

        Passport::actingAs($this->admin); // admin da clínica A

        $this->putJson('/api/v1/clinic/settings', [
            'timezone' => 'Europe/Lisbon',
            'business_hours' => WeeklyScheduleFixtures::grid(),
        ])
            ->assertOk()
            ->assertJsonPath('data.id', $this->clinic->id);

        // Clínica A atualizada.
        $this->assertDatabaseHas('clinics', [
            'id' => $this->clinic->id,
            'timezone' => 'Europe/Lisbon',
        ]);

        // Clínica B inalterada — não há id no path/body, o service resolve pelo ator.
        $this->assertDatabaseHas('clinics', [
            'id' => $clinicB->id,
            'timezone' => 'America/Manaus',
            'opening_time' => '06:00:00',
            'closing_time' => '12:00:00',
        ]);
    });
});

describe('Avisos de agendamento ao paciente', function (): void {
    it('devolve os avisos da clínica nova como booleanos, com lembrete e confirmação desligados e a revisão de agenda ligada', function (): void {
        Passport::actingAs($this->admin);

        $this->getJson('/api/v1/clinic/settings')
            ->assertOk()
            ->assertJsonPath('data.notifications.appointment_reminder', false)
            ->assertJsonPath('data.notifications.appointment_confirmation', false)
            ->assertJsonPath('data.notifications.schedule_review', true);
    });

    it('quem gerencia a clínica liga lembrete e confirmação pelo PUT, e a resposta, o banco e o GET devolvem o salvo como booleano', function (): void {
        Passport::actingAs($this->admin);

        $this->putJson('/api/v1/clinic/settings', [
            'business_hours' => WeeklyScheduleFixtures::grid(),
            'notifications' => [
                'appointment_reminder' => 1,
                'appointment_confirmation' => '1',
                'schedule_review' => 0,
            ],
        ])
            ->assertOk()
            ->assertJsonPath('data.notifications.appointment_reminder', true)
            ->assertJsonPath('data.notifications.appointment_confirmation', true)
            ->assertJsonPath('data.notifications.schedule_review', false);

        $this->assertDatabaseHas('clinics', [
            'id' => $this->clinic->id,
            'notify_appointment_reminder' => true,
            'notify_appointment_confirmation' => true,
            'notify_schedule_review' => false,
        ]);

        $this->getJson('/api/v1/clinic/settings')
            ->assertOk()
            ->assertJsonPath('data.notifications.appointment_reminder', true)
            ->assertJsonPath('data.notifications.appointment_confirmation', true)
            ->assertJsonPath('data.notifications.schedule_review', false);
    });

    it('recusa com 403 FORBIDDEN o PUT dos avisos de quem não tem settings.manage-clinic e mantém os avisos gravados', function (?string $role): void {
        $member = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);

        if ($role !== null) {
            $member->assignRole($role);
        }

        Passport::actingAs($member);

        $this->putJson('/api/v1/clinic/settings', [
            'business_hours' => WeeklyScheduleFixtures::grid(),
            'notifications' => [
                'appointment_reminder' => true,
                'appointment_confirmation' => true,
                'schedule_review' => true,
            ],
        ])
            ->assertForbidden()
            ->assertJsonPath('code', 'FORBIDDEN');

        $this->assertDatabaseHas('clinics', [
            'id' => $this->clinic->id,
            'notify_appointment_reminder' => false,
            'notify_appointment_confirmation' => false,
        ]);
    })->with([
        'só com settings.view-clinic' => ['receptionist'],
        'sem papel' => [null],
    ]);

    it('recusa com 422 o aviso que não é booleano ou que falta no grupo, sem gravar nenhum deles', function (array $notifications, string $field): void {
        Passport::actingAs($this->admin);

        $this->putJson('/api/v1/clinic/settings', [
            'business_hours' => WeeklyScheduleFixtures::grid(),
            'notifications' => $notifications,
        ])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'VALIDATION_ERROR')
            ->assertJsonStructure(['details' => [$field]]);

        $this->assertDatabaseHas('clinics', [
            'id' => $this->clinic->id,
            'notify_appointment_reminder' => false,
            'notify_appointment_confirmation' => false,
        ]);
    })->with([
        'texto no lugar de booleano' => [
            ['appointment_reminder' => 'sim', 'appointment_confirmation' => true, 'schedule_review' => true],
            'notifications.appointment_reminder',
        ],
        'confirmação ausente do grupo' => [
            ['appointment_reminder' => true, 'schedule_review' => true],
            'notifications.appointment_confirmation',
        ],
    ]);
});
