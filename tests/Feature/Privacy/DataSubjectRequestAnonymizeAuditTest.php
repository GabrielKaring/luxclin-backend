<?php

declare(strict_types=1);

use App\Enums\DataSubjectRequestStatus;
use App\Models\Clinic;
use App\Models\DataSubjectRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Passport;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

const ANON_AUDIT_SUBJECT_PII = [
    'name' => 'Marcela Tavares Quintino',
    'email' => 'marcela.quintino@exemplo.com',
    'cpf' => '111.222.333-44',
    'phone' => '(11) 99999-8888',
    'birth_date' => '1990-05-10',
    'gender' => 'female',
    'guardian_name' => 'Rogério Quintino Responsável',
    'guardian_cpf' => '555.666.777-88',
];

function anonAuditActor(Clinic $clinic, string $role): User
{
    $actor = User::factory()->create(['clinic_id' => $clinic->id, 'is_active' => true]);
    app(PermissionRegistrar::class)->setPermissionsTeamId($clinic->id);
    $actor->assignRole($role);

    return $actor;
}

beforeEach(function (): void {
    $this->clinic = Clinic::factory()->create();
    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);

    $this->client = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true, ...ANON_AUDIT_SUBJECT_PII]);
    $this->client->assignRole('client');

    $this->admin = anonAuditActor($this->clinic, 'admin');

    $this->request = DataSubjectRequest::factory()->deletion()->create([
        'clinic_id' => $this->clinic->id,
        'client_id' => $this->client->id,
    ]);

    $this->lastActivityId = (int) DB::table('activity_log')->max('id');
});

describe('auditoria do ato de anonimização', function (): void {
    it('não grava nenhum valor original do titular no histórico de atividade gerado pelo ato', function (): void {
        Passport::actingAs($this->admin);

        $this->postJson("/api/v1/privacy/requests/{$this->request->id}/anonymize")->assertOk();

        $gerado = DB::table('activity_log')
            ->where('id', '>', $this->lastActivityId)
            ->get(['description', 'properties'])
            ->map(fn ($row): string => $row->description."\n".$row->properties)
            ->implode("\n");

        expect($gerado)->not->toBe('');

        foreach (ANON_AUDIT_SUBJECT_PII as $value) {
            expect($gerado)->not->toContain($value);
        }
    });

    it('registra um único evento privacy subject.anonymized com o titular, quem executou e só o id da solicitação', function (string $role): void {
        $actor = $role === 'admin' ? $this->admin : anonAuditActor($this->clinic, $role);

        Passport::actingAs($actor);

        $this->postJson("/api/v1/privacy/requests/{$this->request->id}/anonymize")->assertOk();

        $evento = Activity::query()
            ->where('id', '>', $this->lastActivityId)
            ->where('log_name', 'privacy')
            ->sole();

        expect($evento->description)->toBe('subject.anonymized')
            ->and($evento->subject_type)->toBe($this->client->getMorphClass())
            ->and($evento->subject_id)->toBe($this->client->id)
            ->and($evento->causer_type)->toBe($actor->getMorphClass())
            ->and($evento->causer_id)->toBe($actor->id)
            ->and($evento->properties->toArray())->toBe(['data_subject_request_id' => $this->request->id]);
    })->with(['admin', 'owner']);

    it('não grava nenhuma linha de atualização do titular no log padrão', function (): void {
        Passport::actingAs($this->admin);

        $this->postJson("/api/v1/privacy/requests/{$this->request->id}/anonymize")->assertOk();

        expect($this->client->fresh()->anonymized_at)->not->toBeNull();

        $atualizacoes = Activity::query()
            ->where('id', '>', $this->lastActivityId)
            ->where('log_name', config('activitylog.default_log_name'))
            ->where('subject_type', $this->client->getMorphClass())
            ->where('subject_id', $this->client->id)
            ->where('event', 'updated')
            ->count();

        expect($atualizacoes)->toBe(0);
    });

    it('continua registrando a conclusão da solicitação com status, executor e data de execução', function (): void {
        Passport::actingAs($this->admin);

        $this->postJson("/api/v1/privacy/requests/{$this->request->id}/anonymize")->assertOk();

        $conclusao = Activity::query()
            ->where('id', '>', $this->lastActivityId)
            ->where('subject_type', $this->request->getMorphClass())
            ->where('subject_id', $this->request->id)
            ->where('event', 'updated')
            ->sole();

        $atributos = $conclusao->properties['attributes'];

        expect($atributos['status'])->toBe(DataSubjectRequestStatus::Completed->value)
            ->and($atributos['executed_by'])->toBe($this->admin->id)
            ->and($atributos['executed_at'])->not->toBeNull();
    });

    it('não registra o evento de anonimização quando a execução é recusada', function (int $status, Closure $solicitacao): void {
        $recusada = $solicitacao($this);

        Passport::actingAs($this->admin);

        $this->postJson("/api/v1/privacy/requests/{$recusada->id}/anonymize")->assertStatus($status);

        expect(Activity::query()->where('description', 'subject.anonymized')->exists())->toBeFalse();
    })->with([
        'já concluída' => [409, fn ($test) => DataSubjectRequest::factory()->deletion()->completed()->create([
            'clinic_id' => $test->clinic->id,
            'client_id' => $test->client->id,
            'executed_by' => $test->admin->id,
        ])],
        'solicitação de export' => [422, fn ($test) => DataSubjectRequest::factory()->create([
            'clinic_id' => $test->clinic->id,
            'client_id' => $test->client->id,
        ])],
    ]);
});
