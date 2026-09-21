<?php

declare(strict_types=1);

use App\Models\Clinic;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->clinic = Clinic::factory()->create();

    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);

    $this->admin = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
    $this->admin->assignRole('admin');

    $this->owner = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
    $this->owner->assignRole('owner');

    $this->receptionist = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
    $this->receptionist->assignRole('receptionist');

    $this->professional = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
    $this->professional->assignRole('professional');
});

// ─── GET /api/v1/clinic/settings — feliz ─────────────────────────────────────

describe('GET /api/v1/clinic/settings', function (): void {
    it('retorna 200 com a configuração da própria clínica para admin', function (): void {
        Passport::actingAs($this->admin);

        $this->getJson('/api/v1/clinic/settings')
            ->assertOk()
            ->assertJsonPath('data.id', $this->clinic->id)
            ->assertJsonPath('data.timezone', 'America/Sao_Paulo')
            ->assertJsonPath('data.opening_time', '08:00')
            ->assertJsonPath('data.closing_time', '18:00')
            ->assertJsonPath('data.uses_commission', true);
    });

    it('retorna 200 também para owner', function (): void {
        Passport::actingAs($this->owner);

        $this->getJson('/api/v1/clinic/settings')
            ->assertOk()
            ->assertJsonPath('data.id', $this->clinic->id);
    });

    it('devolve os horários no formato H:i (sem os segundos do Postgres)', function (): void {
        $this->clinic->update(['opening_time' => '07:30', 'closing_time' => '19:30']);

        Passport::actingAs($this->admin);

        $this->getJson('/api/v1/clinic/settings')
            ->assertOk()
            ->assertJsonPath('data.opening_time', '07:30')
            ->assertJsonPath('data.closing_time', '19:30');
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

    it('entrega a configuração completa a recepcionista e profissional, que seguem sem poder editá-la', function (): void {
        foreach ([$this->receptionist, $this->professional] as $actor) {
            Passport::actingAs($actor);

            $this->getJson('/api/v1/clinic/settings')
                ->assertOk()
                ->assertJsonPath('data.id', $this->clinic->id)
                ->assertJsonPath('data.timezone', 'America/Sao_Paulo')
                ->assertJsonPath('data.opening_time', '08:00')
                ->assertJsonPath('data.closing_time', '18:00')
                ->assertJsonPath('data.uses_commission', true);

            $this->putJson('/api/v1/clinic/settings', [
                'timezone' => 'America/Manaus',
                'opening_time' => '09:00',
                'closing_time' => '19:00',
            ])
                ->assertForbidden()
                ->assertJsonPath('code', 'FORBIDDEN');
        }

        expect($this->clinic->fresh()->timezone)->toBe('America/Sao_Paulo');
    });

    it('retorna 401 UNAUTHENTICATED sem token', function (): void {
        $this->getJson('/api/v1/clinic/settings')->assertUnauthorized();
    });
});

// ─── PUT /api/v1/clinic/settings — feliz ─────────────────────────────────────

describe('PUT /api/v1/clinic/settings — feliz', function (): void {
    it('admin altera abertura, fechamento e fuso → 200, persistido e refletido', function (): void {
        Passport::actingAs($this->admin);

        $this->putJson('/api/v1/clinic/settings', [
            'timezone' => 'America/Manaus',
            'opening_time' => '09:00',
            'closing_time' => '19:00',
        ])
            ->assertOk()
            ->assertJsonPath('data.id', $this->clinic->id)
            ->assertJsonPath('data.timezone', 'America/Manaus')
            ->assertJsonPath('data.opening_time', '09:00')
            ->assertJsonPath('data.closing_time', '19:00');

        $this->assertDatabaseHas('clinics', [
            'id' => $this->clinic->id,
            'timezone' => 'America/Manaus',
            'opening_time' => '09:00:00',
            'closing_time' => '19:00:00',
        ]);
    });

    it('owner também consegue atualizar → 200', function (): void {
        Passport::actingAs($this->owner);

        $this->putJson('/api/v1/clinic/settings', [
            'opening_time' => '10:00',
            'closing_time' => '20:00',
        ])->assertOk()
            ->assertJsonPath('data.opening_time', '10:00');
    });

    it('PUT sem timezone preserva o fuso atual (não zera)', function (): void {
        $this->clinic->update(['timezone' => 'America/Manaus']);

        Passport::actingAs($this->admin);

        $this->putJson('/api/v1/clinic/settings', [
            'opening_time' => '09:00',
            'closing_time' => '17:00',
        ])
            ->assertOk()
            ->assertJsonPath('data.timezone', 'America/Manaus')
            ->assertJsonPath('data.opening_time', '09:00')
            ->assertJsonPath('data.closing_time', '17:00');

        $this->assertDatabaseHas('clinics', [
            'id' => $this->clinic->id,
            'timezone' => 'America/Manaus',
        ]);
    });

    it('aceita horários na granularidade de 30 minutos (08:30)', function (): void {
        Passport::actingAs($this->admin);

        $this->putJson('/api/v1/clinic/settings', [
            'opening_time' => '08:30',
            'closing_time' => '18:30',
        ])->assertOk()
            ->assertJsonPath('data.opening_time', '08:30')
            ->assertJsonPath('data.closing_time', '18:30');
    });
});

// ─── PUT — validação 422 VALIDATION_ERROR ───────────────────────────────────

describe('PUT /api/v1/clinic/settings — validação', function (): void {
    it('rejeita timezone IANA inválido com 422 VALIDATION_ERROR', function (): void {
        Passport::actingAs($this->admin);

        $this->putJson('/api/v1/clinic/settings', [
            'timezone' => 'Foo/Bar',
            'opening_time' => '08:00',
            'closing_time' => '18:00',
        ])
            ->assertUnprocessable()
            ->assertJsonPath('error', true)
            ->assertJsonPath('code', 'VALIDATION_ERROR')
            ->assertJsonPath('details.timezone', ['O campo fuso horário deve ser um fuso horário válido.']);
    });

    it('rejeita opening_time igual ao closing_time', function (): void {
        Passport::actingAs($this->admin);

        $this->putJson('/api/v1/clinic/settings', [
            'opening_time' => '10:00',
            'closing_time' => '10:00',
        ])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'VALIDATION_ERROR')
            ->assertJsonPath('details.closing_time', ['O horário de fechamento deve ser posterior ao de abertura.']);
    });

    it('rejeita opening_time posterior ao closing_time', function (): void {
        Passport::actingAs($this->admin);

        $this->putJson('/api/v1/clinic/settings', [
            'opening_time' => '18:00',
            'closing_time' => '08:00',
        ])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'VALIDATION_ERROR')
            ->assertJsonPath('details.closing_time', ['O horário de fechamento deve ser posterior ao de abertura.']);
    });

    it('rejeita minuto fora da granularidade de 30 min (08:15)', function (): void {
        Passport::actingAs($this->admin);

        $this->putJson('/api/v1/clinic/settings', [
            'opening_time' => '08:15',
            'closing_time' => '18:00',
        ])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'VALIDATION_ERROR')
            ->assertJsonPath('details.opening_time', ['O horário deve estar em intervalos de 30 minutos (ex.: 08:00 ou 08:30).']);
    });

    it('rejeita ausência dos horários obrigatórios', function (): void {
        Passport::actingAs($this->admin);

        $this->putJson('/api/v1/clinic/settings', [])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'VALIDATION_ERROR')
            ->assertJsonPath('details.opening_time', ['O campo horário de abertura é obrigatório quando grade de funcionamento não é enviado.'])
            ->assertJsonPath('details.closing_time', ['O campo horário de fechamento é obrigatório quando grade de funcionamento não é enviado.']);
    });

    it('rejeita formato de horário inválido (não H:i)', function (): void {
        Passport::actingAs($this->admin);

        $this->putJson('/api/v1/clinic/settings', [
            'opening_time' => '8h',
            'closing_time' => '18:00',
        ])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'VALIDATION_ERROR');
    });
});

// ─── PUT — gating de papel (403 FORBIDDEN) ───────────────────────────────────

describe('PUT /api/v1/clinic/settings — gating de papel', function (): void {
    it('retorna 403 FORBIDDEN para receptionist', function (): void {
        Passport::actingAs($this->receptionist);

        $this->putJson('/api/v1/clinic/settings', [
            'opening_time' => '09:00',
            'closing_time' => '19:00',
        ])->assertForbidden()
            ->assertJsonPath('error', true)
            ->assertJsonPath('code', 'FORBIDDEN')
            ->assertJsonPath('message', 'Acesso negado.');

        // Nada foi alterado.
        $this->assertDatabaseHas('clinics', [
            'id' => $this->clinic->id,
            'opening_time' => '08:00:00',
            'closing_time' => '18:00:00',
        ]);
    });

    it('retorna 403 FORBIDDEN para professional', function (): void {
        Passport::actingAs($this->professional);

        $this->putJson('/api/v1/clinic/settings', [
            'opening_time' => '09:00',
            'closing_time' => '19:00',
        ])->assertForbidden()
            ->assertJsonPath('error', true)
            ->assertJsonPath('code', 'FORBIDDEN');
    });

    it('retorna 401 UNAUTHENTICATED sem token', function (): void {
        $this->putJson('/api/v1/clinic/settings', [
            'opening_time' => '09:00',
            'closing_time' => '19:00',
        ])->assertUnauthorized();
    });
});

// ─── Remuneração por comissão ────────────────────────────────────────────────

describe('Uso de comissão da clínica', function (): void {
    it('nasce ligada e o admin desliga e religa pelo PUT, com o valor persistido e relido', function (): void {
        expect($this->clinic->fresh()->uses_commission)->toBeTrue();

        Passport::actingAs($this->admin);

        $this->putJson('/api/v1/clinic/settings', [
            'opening_time' => '08:00',
            'closing_time' => '18:00',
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
            'opening_time' => '08:00',
            'closing_time' => '18:00',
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
            'opening_time' => '08:00',
            'closing_time' => '18:00',
            'uses_commission' => 0,
        ])
            ->assertOk()
            ->assertJsonPath('data.uses_commission', false);
    });

    it('PUT sem a flag preserva a decisão atual da clínica', function (): void {
        $this->clinic->update(['uses_commission' => false]);

        Passport::actingAs($this->admin);

        $this->putJson('/api/v1/clinic/settings', [
            'opening_time' => '09:00',
            'closing_time' => '17:00',
        ])
            ->assertOk()
            ->assertJsonPath('data.uses_commission', false)
            ->assertJsonPath('data.opening_time', '09:00');

        $this->assertDatabaseHas('clinics', [
            'id' => $this->clinic->id,
            'uses_commission' => false,
        ]);
    });

    it('rejeita valor não booleano com 422 e não altera a clínica', function (): void {
        Passport::actingAs($this->admin);

        $response = $this->putJson('/api/v1/clinic/settings', [
            'opening_time' => '08:00',
            'closing_time' => '18:00',
            'uses_commission' => 'talvez',
        ])
            ->assertUnprocessable()
            ->assertJsonPath('error', true)
            ->assertJsonPath('code', 'VALIDATION_ERROR');

        expect($response->json('details.uses_commission'))->toBeArray()->not->toBeEmpty();

        $this->assertDatabaseHas('clinics', [
            'id' => $this->clinic->id,
            'uses_commission' => true,
        ]);
    });

    it('receptionist e professional não conseguem desligar a comissão', function (): void {
        foreach ([$this->receptionist, $this->professional] as $actor) {
            Passport::actingAs($actor);

            $this->putJson('/api/v1/clinic/settings', [
                'opening_time' => '08:00',
                'closing_time' => '18:00',
                'uses_commission' => false,
            ])
                ->assertForbidden()
                ->assertJsonPath('code', 'FORBIDDEN');
        }

        $this->assertDatabaseHas('clinics', [
            'id' => $this->clinic->id,
            'uses_commission' => true,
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
            'opening_time' => '09:00',
            'closing_time' => '19:00',
        ])
            ->assertOk()
            ->assertJsonPath('data.id', $this->clinic->id);

        // Clínica A atualizada.
        $this->assertDatabaseHas('clinics', [
            'id' => $this->clinic->id,
            'timezone' => 'Europe/Lisbon',
            'opening_time' => '09:00:00',
            'closing_time' => '19:00:00',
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
