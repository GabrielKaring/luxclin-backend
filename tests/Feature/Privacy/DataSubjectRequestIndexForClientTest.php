<?php

declare(strict_types=1);

use App\Models\Clinic;
use App\Models\DataSubjectRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->clinic = Clinic::factory()->create();

    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);

    $this->client = User::factory()->create([
        'clinic_id' => $this->clinic->id,
        'is_active' => true,
    ]);
    $this->client->assignRole('client');

    $this->admin = User::factory()->create([
        'clinic_id' => $this->clinic->id,
        'is_active' => true,
    ]);
    $this->admin->assignRole('admin');
});

// ─── Caminho feliz ───────────────────────────────────────────────────────────

it('GET /api/v1/privacy/requests/clients/{client} lista as solicitações do titular informado (admin)', function (): void {
    $requests = DataSubjectRequest::factory()->count(2)->create([
        'clinic_id' => $this->clinic->id,
        'client_id' => $this->client->id,
    ]);

    Passport::actingAs($this->admin);

    $response = $this->getJson("/api/v1/privacy/requests/clients/{$this->client->id}")
        ->assertOk()
        ->assertJsonStructure(['data' => [['id', 'client_id', 'type', 'status']]])
        ->assertJsonCount(2, 'data');

    $ids = collect($response->json('data'))->pluck('id');

    expect($ids->sort()->values()->all())
        ->toEqual($requests->pluck('id')->sort()->values()->all());
});

// ─── Isolamento de tenant ────────────────────────────────────────────────────

it('GET /api/v1/privacy/requests/clients/{client} retorna 404 ao tentar listar titular de outra clínica (sem oráculo de existência)', function (): void {
    $otherClinic = Clinic::factory()->create();
    $otherClient = User::factory()->create(['clinic_id' => $otherClinic->id, 'is_active' => true]);
    app(PermissionRegistrar::class)->setPermissionsTeamId($otherClinic->id);
    $otherClient->assignRole('client');

    DataSubjectRequest::factory()->create([
        'clinic_id' => $otherClinic->id,
        'client_id' => $otherClient->id,
    ]);

    // admin da clínica atual tenta ler as solicitações de um titular da outra clínica
    Passport::actingAs($this->admin);

    $this->getJson("/api/v1/privacy/requests/clients/{$otherClient->id}")
        ->assertNotFound()
        ->assertJsonPath('error', true)
        ->assertJsonPath('code', 'NOT_FOUND');

    // sanidade: o admin da própria clínica consegue listar o titular legítimo
    Passport::actingAs($this->admin);
    $this->getJson("/api/v1/privacy/requests/clients/{$this->client->id}")->assertOk();
});

it('GET /api/v1/privacy/requests/clients/{client} retorna 404 quando o {client} existe na mesma clínica mas não tem role client', function (): void {
    $notAClient = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);
    $notAClient->assignRole('professional');

    Passport::actingAs($this->admin);

    $this->getJson("/api/v1/privacy/requests/clients/{$notAClient->id}")
        ->assertNotFound()
        ->assertJsonPath('error', true)
        ->assertJsonPath('code', 'NOT_FOUND');
});

describe('visão da clínica na listagem', function (): void {
    it('devolve origem clinic, autor, nome do autor, canal e observação da solicitação registrada pela clínica', function (): void {
        $registrar = User::factory()->create(['clinic_id' => $this->clinic->id, 'name' => 'Recepção Que Registrou']);
        $registered = DataSubjectRequest::factory()->registeredByClinic($registrar)->create([
            'clinic_id' => $this->clinic->id,
            'client_id' => $this->client->id,
            'notes' => 'Pedido feito no balcão',
        ]);

        Passport::actingAs($this->admin);

        $row = $this->getJson("/api/v1/privacy/requests/clients/{$this->client->id}")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->json('data.0');

        expect($row['id'])->toBe($registered->id)
            ->and($row['origin'])->toBe('clinic')
            ->and($row['registered_by'])->toBe($registrar->id)
            ->and($row['registered_by_name'])->toBe('Recepção Que Registrou')
            ->and($row['channel'])->toBe('phone')
            ->and($row['notes'])->toBe('Pedido feito no balcão');
    });

    it('mantém o nome do autor depois que ele é excluído', function (): void {
        $registrar = User::factory()->create(['clinic_id' => $this->clinic->id, 'name' => 'Recepção Já Excluída']);
        DataSubjectRequest::factory()->registeredByClinic($registrar)->create([
            'clinic_id' => $this->clinic->id,
            'client_id' => $this->client->id,
        ]);
        $registrar->delete();

        Passport::actingAs($this->admin);

        $this->getJson("/api/v1/privacy/requests/clients/{$this->client->id}")
            ->assertOk()
            ->assertJsonPath('data.0.registered_by', $registrar->id)
            ->assertJsonPath('data.0.registered_by_name', 'Recepção Já Excluída');
    });

    it('devolve origem subject e autor, nome do autor, canal e observação nulos no pedido aberto pelo titular', function (): void {
        DataSubjectRequest::factory()->create([
            'clinic_id' => $this->clinic->id,
            'client_id' => $this->client->id,
        ]);

        Passport::actingAs($this->admin);

        $this->getJson("/api/v1/privacy/requests/clients/{$this->client->id}")
            ->assertOk()
            ->assertJsonPath('data.0.origin', 'subject')
            ->assertJsonPath('data.0.registered_by', null)
            ->assertJsonPath('data.0.registered_by_name', null)
            ->assertJsonPath('data.0.channel', null)
            ->assertJsonPath('data.0.notes', null);
    });

    it('mantém o número de consultas quando cresce o número de solicitações com autores e executores distintos', function (): void {
        $seed = function (int $count): void {
            foreach (range(1, $count) as $_) {
                DataSubjectRequest::factory()
                    ->registeredByClinic(User::factory()->create(['clinic_id' => $this->clinic->id]))
                    ->completed()
                    ->create([
                        'clinic_id' => $this->clinic->id,
                        'client_id' => $this->client->id,
                        'executed_by' => User::factory()->create(['clinic_id' => $this->clinic->id])->id,
                    ]);
            }
        };

        $countQueries = function (): int {
            Passport::actingAs($this->admin);
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->getJson("/api/v1/privacy/requests/clients/{$this->client->id}")->assertOk();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };

        $seed(1);
        $countQueries();
        $baseline = $countQueries();

        $seed(4);

        $response = $this->getJson("/api/v1/privacy/requests/clients/{$this->client->id}")->assertJsonCount(5, 'data');

        expect(collect($response->json('data'))->pluck('registered_by_name')->filter()->unique())->toHaveCount(5)
            ->and($countQueries())->toBe($baseline);
    });
});
