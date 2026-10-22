<?php

declare(strict_types=1);

use App\Models\Clinic;
use App\Models\DataSubjectRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Passport\Passport;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

const CLINIC_REGISTERED_REQUEST_KEYS = [
    'id', 'client_id', 'type', 'status', 'executed_by', 'executed_by_name', 'executed_at', 'created_at', 'updated_at',
    'origin', 'registered_by', 'registered_by_name', 'channel', 'notes',
];

beforeEach(function (): void {
    $this->clinic = Clinic::factory()->create();

    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);

    $this->client = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
    $this->client->assignRole('client');

    $this->admin = User::factory()->create([
        'clinic_id' => $this->clinic->id,
        'is_active' => true,
        'name' => 'Recepção Responsável',
    ]);
    $this->admin->assignRole('admin');

    $this->url = fn (string $clientId): string => "/api/v1/privacy/requests/clients/{$clientId}";
});

describe('registro pela clínica', function (): void {
    it('cria a solicitação pendente com origem clinic, autor, canal e observação e devolve a visão da clínica', function (string $type, string $channel): void {
        Passport::actingAs($this->admin);

        $response = $this->postJson(($this->url)($this->client->id), [
            'type' => $type,
            'channel' => $channel,
            'notes' => 'Paciente pediu no balcão.',
        ])->assertCreated()
            ->assertJsonPath('data.client_id', $this->client->id)
            ->assertJsonPath('data.type', $type)
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.origin', 'clinic')
            ->assertJsonPath('data.registered_by', $this->admin->id)
            ->assertJsonPath('data.registered_by_name', 'Recepção Responsável')
            ->assertJsonPath('data.channel', $channel)
            ->assertJsonPath('data.notes', 'Paciente pediu no balcão.')
            ->assertJsonPath('data.executed_by', null)
            ->assertJsonPath('data.executed_at', null);

        expect(array_keys($response->json('data')))->toEqualCanonicalizing(CLINIC_REGISTERED_REQUEST_KEYS);

        $this->assertDatabaseCount('data_subject_requests', 1);
        $this->assertDatabaseHas('data_subject_requests', [
            'id' => $response->json('data.id'),
            'clinic_id' => $this->clinic->id,
            'client_id' => $this->client->id,
            'type' => $type,
            'status' => 'pending',
            'origin' => 'clinic',
            'registered_by' => $this->admin->id,
            'channel' => $channel,
            'notes' => 'Paciente pediu no balcão.',
        ]);
    })->with([
        'exportação por telefone' => ['export', 'phone'],
        'exclusão presencial' => ['deletion', 'in_person'],
    ]);

    it('grava o created do histórico com o ator como causer e registered_by nos atributos', function (): void {
        Passport::actingAs($this->admin);

        $id = $this->postJson(($this->url)($this->client->id), ['type' => 'deletion', 'channel' => 'whatsapp'])
            ->assertCreated()
            ->json('data.id');

        $activity = Activity::query()
            ->where('subject_type', (new DataSubjectRequest)->getMorphClass())
            ->where('subject_id', $id)
            ->where('event', 'created')
            ->sole();

        expect($activity->causer_type)->toBe($this->admin->getMorphClass())
            ->and($activity->causer_id)->toBe($this->admin->id)
            ->and($activity->properties['attributes']['registered_by'])->toBe($this->admin->id)
            ->and($activity->properties['attributes']['client_id'])->toBe($this->client->id);
    });
});

describe('autorização', function (): void {
    it('responde 401 sem autenticação e não cria nada', function (): void {
        $this->postJson(($this->url)($this->client->id), ['type' => 'export', 'channel' => 'phone'])
            ->assertUnauthorized()
            ->assertJsonPath('code', 'UNAUTHENTICATED');

        $this->assertDatabaseCount('data_subject_requests', 0);
    });

    it('responde 403 a quem não tem privacy.manage e não cria nada', function (string $role): void {
        $user = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
        $user->assignRole($role);

        Passport::actingAs($user);

        $this->postJson(($this->url)($this->client->id), ['type' => 'export', 'channel' => 'phone'])
            ->assertForbidden()
            ->assertJsonPath('code', 'FORBIDDEN');

        $this->assertDatabaseCount('data_subject_requests', 0);
    })->with(['professional', 'receptionist', 'client']);
});

describe('alvo fora do alcance da clínica', function (): void {
    it('responde 404 idêntico ao de um uuid inexistente e não cria nada', function (string $targetId): void {
        $payload = ['type' => 'deletion', 'channel' => 'email'];

        Passport::actingAs($this->admin);

        $missing = $this->postJson(($this->url)((string) Str::uuid()), $payload)
            ->assertNotFound()
            ->assertJsonPath('code', 'NOT_FOUND');

        $this->postJson(($this->url)($targetId), $payload)
            ->assertNotFound()
            ->assertExactJson($missing->json());

        $this->assertDatabaseCount('data_subject_requests', 0);
    })->with([
        'paciente de outra clínica' => function (): string {
            $otherClinic = Clinic::factory()->create();
            app(PermissionRegistrar::class)->setPermissionsTeamId($otherClinic->id);
            $otherClient = User::factory()->create(['clinic_id' => $otherClinic->id, 'is_active' => true]);
            $otherClient->assignRole('client');

            return $otherClient->id;
        },
        'paciente anonimizado de outra clínica' => function (): string {
            $otherClinic = Clinic::factory()->create();
            app(PermissionRegistrar::class)->setPermissionsTeamId($otherClinic->id);
            $otherClient = User::factory()->create(['clinic_id' => $otherClinic->id, 'is_active' => false, 'anonymized_at' => now()]);
            $otherClient->assignRole('client');

            return $otherClient->id;
        },
        'usuário da mesma clínica que não é cliente' => function (): string {
            $professional = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
            $professional->assignRole('professional');

            return $professional->id;
        },
    ]);
});

describe('validação', function (): void {
    it('responde 422 VALIDATION_ERROR com o campo em details e não cria nada', function (array $payload, string $field): void {
        Passport::actingAs($this->admin);

        $this->postJson(($this->url)($this->client->id), $payload)
            ->assertUnprocessable()
            ->assertJsonPath('error', true)
            ->assertJsonPath('code', 'VALIDATION_ERROR')
            ->assertJsonValidationErrors($field, 'details');

        $this->assertDatabaseCount('data_subject_requests', 0);
    })->with([
        'type ausente' => [['channel' => 'phone'], 'type'],
        'type fora do enum' => [['type' => 'anonymization', 'channel' => 'phone'], 'type'],
        'channel ausente' => [['type' => 'export'], 'channel'],
        'channel fora do enum' => [['type' => 'export', 'channel' => 'telegram'], 'channel'],
        'notes com 501 caracteres' => [['type' => 'export', 'channel' => 'phone', 'notes' => str_repeat('a', 501)], 'notes'],
        'notes que não é string' => [['type' => 'export', 'channel' => 'phone', 'notes' => ['texto']], 'notes'],
    ]);

    it('aceita notes no limite de 500 caracteres, nula ou ausente', function (array $notes, ?string $stored): void {
        Passport::actingAs($this->admin);

        $id = $this->postJson(($this->url)($this->client->id), ['type' => 'export', 'channel' => 'other', ...$notes])
            ->assertCreated()
            ->assertJsonPath('data.notes', $stored)
            ->json('data.id');

        expect(DataSubjectRequest::query()->findOrFail($id)->notes)->toBe($stored);
    })->with([
        '500 caracteres' => [['notes' => str_repeat('a', 500)], str_repeat('a', 500)],
        'nula' => [['notes' => null], null],
        'ausente' => [[], null],
    ]);
});

describe('pendente do mesmo tipo', function (): void {
    it('responde 409 RESOURCE_CONFLICT e não cria nada quando o paciente já tem pendente do mesmo tipo', function (bool $openedByClinic): void {
        $existing = DataSubjectRequest::factory()->deletion();
        $existing = $openedByClinic ? $existing->registeredByClinic($this->admin) : $existing;
        $existing->create(['clinic_id' => $this->clinic->id, 'client_id' => $this->client->id]);

        Passport::actingAs($this->admin);

        $this->postJson(($this->url)($this->client->id), ['type' => 'deletion', 'channel' => 'phone'])
            ->assertConflict()
            ->assertExactJson([
                'error' => true,
                'code' => 'RESOURCE_CONFLICT',
                'message' => 'Já existe uma solicitação pendente deste tipo para este paciente.',
                'suggestions' => [],
            ]);

        $this->assertDatabaseCount('data_subject_requests', 1);
    })->with([
        'pendente aberta pelo titular' => [false],
        'pendente registrada pela clínica' => [true],
    ]);

    it('aceita com 201 quando a anterior é de outro tipo ou já foi concluída', function (string $previousState): void {
        DataSubjectRequest::factory()->{$previousState}()->create(['clinic_id' => $this->clinic->id, 'client_id' => $this->client->id]);

        Passport::actingAs($this->admin);

        $this->postJson(($this->url)($this->client->id), ['type' => 'export', 'channel' => 'email'])
            ->assertCreated()
            ->assertJsonPath('data.status', 'pending');

        $this->assertDatabaseCount('data_subject_requests', 2);
    })->with([
        'pendente de exclusão' => ['deletion'],
        'exportação concluída' => ['completed'],
    ]);

    it('aceita com 201 quando a pendente do mesmo tipo é de outro paciente da clínica', function (): void {
        $otherClient = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
        $otherClient->assignRole('client');
        DataSubjectRequest::factory()->create(['clinic_id' => $this->clinic->id, 'client_id' => $otherClient->id]);

        Passport::actingAs($this->admin);

        $this->postJson(($this->url)($this->client->id), ['type' => 'export', 'channel' => 'phone'])
            ->assertCreated()
            ->assertJsonPath('data.client_id', $this->client->id);
    });

    it('responde 404 e não 409 para paciente de outra clínica com pendente do mesmo tipo', function (): void {
        $otherClinic = Clinic::factory()->create();
        app(PermissionRegistrar::class)->setPermissionsTeamId($otherClinic->id);
        $otherClient = User::factory()->create(['clinic_id' => $otherClinic->id, 'is_active' => true]);
        $otherClient->assignRole('client');
        DataSubjectRequest::factory()->create(['clinic_id' => $otherClinic->id, 'client_id' => $otherClient->id]);

        Passport::actingAs($this->admin);

        $this->postJson(($this->url)($otherClient->id), ['type' => 'export', 'channel' => 'phone'])
            ->assertNotFound()
            ->assertJsonPath('code', 'NOT_FOUND');

        $this->assertDatabaseCount('data_subject_requests', 1);
    });
});

describe('paciente já anonimizado', function (): void {
    beforeEach(function (): void {
        $this->client->forceFill(['is_active' => false, 'anonymized_at' => now()])->save();
    });

    it('responde 409 RESOURCE_CONFLICT de paciente anonimizado e não cria nada', function (string $type): void {
        Passport::actingAs($this->admin);

        $this->postJson(($this->url)($this->client->id), ['type' => $type, 'channel' => 'phone'])
            ->assertConflict()
            ->assertExactJson([
                'error' => true,
                'code' => 'RESOURCE_CONFLICT',
                'message' => 'Este paciente já foi anonimizado.',
                'suggestions' => [],
            ]);

        $this->assertDatabaseCount('data_subject_requests', 0);
    })->with(['export', 'deletion']);

    it('responde com a mensagem de anonimizado e não a de pendente quando também há pendente do mesmo tipo', function (): void {
        DataSubjectRequest::factory()->deletion()->create(['clinic_id' => $this->clinic->id, 'client_id' => $this->client->id]);

        Passport::actingAs($this->admin);

        $this->postJson(($this->url)($this->client->id), ['type' => 'deletion', 'channel' => 'phone'])
            ->assertConflict()
            ->assertJsonPath('code', 'RESOURCE_CONFLICT')
            ->assertJsonPath('message', 'Este paciente já foi anonimizado.');

        $this->assertDatabaseCount('data_subject_requests', 1);
    });
});
