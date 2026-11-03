<?php

declare(strict_types=1);

use App\Models\ClientImport;
use App\Models\Clinic;
use App\Models\ClinicSubscription;
use App\Models\User;
use App\Repositories\Contracts\ClientImportAuditRepositoryInterface;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Passport\Passport;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Role;
use Tests\Support\ClientImportCsv;
use Tests\Support\FailingClientImportAudit;

uses(RefreshDatabase::class);

const CLIENT_IMPORT_HTTP_NOW = '2026-11-03 15:00:00';

const CLIENT_IMPORT_HTTP_URL = '/api/v1/clients/imports';

const CLIENT_IMPORT_HTTP_ANY_ID = '0195f0c1-7d2a-7000-8000-000000000001';

const CLIENT_IMPORT_HTTP_ACTIVE = 'Já existe uma importação de pacientes em andamento nesta clínica. Aguarde terminar.';

function clientImportHttpRequestedBy(User $requester, array $attributes = []): ClientImport
{
    return ClientImport::factory()->create([
        'clinic_id' => $requester->clinic_id,
        'requested_by' => $requester->id,
        ...$attributes,
    ]);
}

function clientImportHttpCount(): int
{
    return ClientImport::query()->withoutGlobalScope('tenant')->count();
}

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse(CLIENT_IMPORT_HTTP_NOW, 'UTC'));

    Storage::fake(config('clinical.disk'));

    $this->clinic = Clinic::factory()->create();
    $this->otherClinic = Clinic::factory()->create();

    $this->owner = ClientImportCsv::member($this->clinic, 'owner');
    $this->admin = ClientImportCsv::member($this->clinic, 'admin');
    $this->foreignAdmin = ClientImportCsv::member($this->otherClinic, 'admin');
});

describe('POST /api/v1/clients/imports', function (): void {
    it('aceita com 202 em análise, guarda o arquivo no caminho da clínica, registra só id e contagem na auditoria e não cria paciente', function (): void {
        Passport::actingAs($this->admin);
        $usersBefore = User::query()->withoutGlobalScopes()->withTrashed()->count();

        $response = $this->post(CLIENT_IMPORT_HTTP_URL, [
            'file' => ClientImportCsv::upload(
                [ClientImportCsv::row(1), ClientImportCsv::row(2)],
                [...ClientImportCsv::HEADER, 'Situação'],
            ),
        ], ['Accept' => 'application/json'])->assertStatus(202);

        $data = $response->json('data');
        $import = ClientImport::query()->sole();

        expect(array_keys($data))->toBe(['id', 'status', 'progress', 'columns', 'mapping', 'default_gender', 'totals', 'result', 'report_url', 'created_at', 'expires_at'])
            ->and($data['id'])->toBe($import->id)
            ->and($data['status'])->toBe('analyzing')
            ->and($data['progress'])->toBe(['processed' => 0, 'total' => 2])
            ->and($data['totals'])->toBeNull()
            ->and($data['result'])->toBeNull()
            ->and($data['report_url'])->toBeNull()
            ->and($data['default_gender'])->toBeNull()
            ->and($data['created_at'])->toBe('2026-11-03T15:00:00.000000Z')
            ->and($data['expires_at'])->toBe('2026-11-04T15:00:00.000000Z')
            ->and($import->clinic_id)->toBe($this->clinic->id)
            ->and($import->requested_by)->toBe($this->admin->id);

        Storage::disk(config('clinical.disk'))
            ->assertExists("clinics/{$this->clinic->id}/imports/clients/{$import->id}/source.csv");

        $audit = Activity::query()->where('log_name', 'client-imports')->sole();

        expect($audit->description)->toBe('client_import.requested')
            ->and($audit->properties->toArray())->toBe(['import_id' => $import->id, 'rows' => 2])
            ->and($audit->causer_id)->toBe($this->admin->id)
            ->and($audit->subject_id)->toBe($this->clinic->id)
            ->and(User::query()->withoutGlobalScopes()->withTrashed()->count())->toBe($usersBefore);

        $shown = $this->getJson(CLIENT_IMPORT_HTTP_URL."/{$import->id}")->assertOk()->json('data');

        expect($shown['status'])->toBe('analyzed')
            ->and($shown['progress'])->toBe(['processed' => 2, 'total' => 2])
            ->and($shown['totals'])->toBe(['rows' => 2, 'valid' => 2, 'duplicated' => 0, 'rejected' => 0])
            ->and($shown['mapping'])->toBe([
                'full_name' => 0, 'cpf' => 1, 'birth_date' => 2, 'phone' => 3, 'email' => 4,
                'gender' => 5, 'guardian_name' => 6, 'guardian_cpf' => 7, 'notes' => 8,
            ])
            ->and($shown['columns'][0])->toBe(['index' => 0, 'header' => 'Nome completo', 'field' => 'full_name'])
            ->and($shown['columns'][9])->toBe(['index' => 9, 'header' => 'Situação', 'field' => null]);
    });

    it('recusa o arquivo com 422 em details.file e não abre pedido', function (Closure $file, ?string $message): void {
        Queue::fake();
        Passport::actingAs($this->admin);

        $response = $this->post(CLIENT_IMPORT_HTTP_URL, array_filter(['file' => $file()]), ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'VALIDATION_ERROR');

        expect($response->json('details.file'))->toBeArray()->not->toBeEmpty()
            ->and(clientImportHttpCount())->toBe(0);

        if ($message !== null) {
            expect($response->json('details.file'))->toContain($message);
        }
    })->with([
        'ausente' => [fn (): null => null, null],
        'extensão diferente de .csv' => [fn (): UploadedFile => ClientImportCsv::upload([ClientImportCsv::row(1)], name: 'pacientes.txt'), null],
        'maior que 2 MB' => [fn (): UploadedFile => UploadedFile::fake()->create('pacientes.csv', 2049), null],
        'sem cabeçalho' => [fn (): UploadedFile => UploadedFile::fake()->createWithContent('pacientes.csv', "\r\n\r\n"), null],
        'sem nenhuma linha de paciente' => [fn (): UploadedFile => ClientImportCsv::upload([]), null],
        'com 2.001 linhas' => [fn (): UploadedFile => ClientImportCsv::uploadOf(2001), 'Divida em arquivos de até 2.000 linhas.'],
    ]);

    it('aceita o arquivo com exatamente 2.000 linhas', function (): void {
        Queue::fake();
        Passport::actingAs($this->admin);

        $this->post(CLIENT_IMPORT_HTTP_URL, ['file' => ClientImportCsv::uploadOf(2000)], ['Accept' => 'application/json'])
            ->assertStatus(202)
            ->assertJsonPath('data.progress.total', 2000);
    });

    it('recusa a associação de colunas com 422 em details.mapping e não abre pedido', function (array $header, ?array $mapping): void {
        Queue::fake();
        Passport::actingAs($this->admin);

        $this->post(CLIENT_IMPORT_HTTP_URL, array_filter([
            'file' => ClientImportCsv::upload([array_slice(ClientImportCsv::row(1), 0, count($header))], $header),
            'mapping' => $mapping,
        ]), ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'VALIDATION_ERROR')
            ->assertJsonStructure(['details' => ['mapping']]);

        expect(clientImportHttpCount())->toBe(0);
    })->with([
        'campo obrigatório sem coluna' => [ClientImportCsv::HEADER, ['full_name' => 0, 'cpf' => 1, 'birth_date' => 2]],
        'índice fora do arquivo' => [ClientImportCsv::HEADER, ['full_name' => 0, 'cpf' => 1, 'birth_date' => 2, 'phone' => 9]],
        'a mesma coluna em dois campos' => [ClientImportCsv::HEADER, ['full_name' => 0, 'cpf' => 1, 'birth_date' => 2, 'phone' => 3, 'notes' => 3]],
    ]);

    it('aceita sem mapping o cabeçalho que não associa Telefone e recusa cada linha pelo obrigatório sem coluna', function (): void {
        Passport::actingAs($this->admin);
        $header = ['Nome completo', 'CPF', 'Data de nascimento', 'Gênero'];
        $row = [...array_slice(ClientImportCsv::row(1), 0, 3), 'Feminino'];

        $id = $this->post(CLIENT_IMPORT_HTTP_URL, [
            'file' => ClientImportCsv::upload([$row], $header),
        ], ['Accept' => 'application/json'])->assertStatus(202)->json('data.id');

        $shown = $this->getJson(CLIENT_IMPORT_HTTP_URL."/{$id}")->assertOk()->json('data');
        $lines = $this->getJson(CLIENT_IMPORT_HTTP_URL."/{$id}/rows")->assertOk()->json('data');

        expect($shown['status'])->toBe('analyzed')
            ->and($shown['totals'])->toBe(['rows' => 1, 'valid' => 0, 'duplicated' => 0, 'rejected' => 1])
            ->and(array_column($shown['columns'], 'field'))->toBe(['full_name', 'cpf', 'birth_date', 'gender'])
            ->and($lines)->toHaveCount(1)
            ->and($lines[0]['status'])->toBe('rejected')
            ->and($lines[0]['errors'])->toBe([[
                'column' => null, 'header' => null, 'field' => 'phone', 'value' => null,
                'message' => 'Telefone: sem coluna associada',
            ]]);
    });

    it('recusa gênero padrão fora de male, female e other com 422 em details.default_gender', function (): void {
        Queue::fake();
        Passport::actingAs($this->admin);

        $this->post(CLIENT_IMPORT_HTTP_URL, [
            'file' => ClientImportCsv::upload([ClientImportCsv::row(1)]),
            'default_gender' => 'feminino',
        ], ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertJsonStructure(['details' => ['default_gender']]);

        expect(clientImportHttpCount())->toBe(0);
    });

    it('responde 409 quando um colega da mesma clínica tem pedido em andamento, sem abrir outro nem guardar arquivo', function (): void {
        Queue::fake();
        $active = clientImportHttpRequestedBy($this->owner, ['status' => 'importing']);
        Passport::actingAs($this->admin);

        $this->post(CLIENT_IMPORT_HTTP_URL, ['file' => ClientImportCsv::upload([ClientImportCsv::row(1)])], ['Accept' => 'application/json'])
            ->assertConflict()
            ->assertJsonPath('code', 'RESOURCE_CONFLICT')
            ->assertJsonPath('message', CLIENT_IMPORT_HTTP_ACTIVE);

        expect(ClientImport::query()->pluck('id')->all())->toBe([$active->id])
            ->and(Storage::disk(config('clinical.disk'))->allFiles())->toBe([]);
    });

    it('responde 500 sem gravar pedido nem deixar o arquivo no disco quando a auditoria falha depois do upload', function (): void {
        Queue::fake();
        app()->instance(ClientImportAuditRepositoryInterface::class, new FailingClientImportAudit);
        Passport::actingAs($this->admin);

        $this->post(CLIENT_IMPORT_HTTP_URL, ['file' => ClientImportCsv::upload([ClientImportCsv::row(1)])], ['Accept' => 'application/json'])
            ->assertServerError();

        expect(clientImportHttpCount())->toBe(0)
            ->and(Storage::disk(config('clinical.disk'))->allFiles())->toBe([]);

        Queue::assertNothingPushed();
    });

    it('não barra o pedido por importação em andamento de outra clínica', function (): void {
        Queue::fake();
        clientImportHttpRequestedBy($this->foreignAdmin, ['status' => 'analyzing', 'totals' => null]);
        Passport::actingAs($this->admin);

        $this->post(CLIENT_IMPORT_HTTP_URL, ['file' => ClientImportCsv::upload([ClientImportCsv::row(1)])], ['Accept' => 'application/json'])
            ->assertStatus(202);
    });

    it('recusa o 11º pedido do mesmo usuário no minuto com 429 TOO_MANY_REQUESTS', function (): void {
        Queue::fake();
        Passport::actingAs($this->admin);

        foreach (range(1, 10) as $_) {
            ClientImport::query()->update(['status' => 'analyzed']);

            $this->post(CLIENT_IMPORT_HTTP_URL, ['file' => ClientImportCsv::upload([ClientImportCsv::row(1)])], ['Accept' => 'application/json'])
                ->assertStatus(202);
        }

        ClientImport::query()->update(['status' => 'analyzed']);

        $response = $this->post(CLIENT_IMPORT_HTTP_URL, ['file' => ClientImportCsv::upload([ClientImportCsv::row(1)])], ['Accept' => 'application/json'])
            ->assertTooManyRequests()
            ->assertJsonPath('code', 'TOO_MANY_REQUESTS');

        expect((int) $response->headers->get('Retry-After'))->toBeGreaterThan(0)
            ->and(clientImportHttpCount())->toBe(10);
    });
});

describe('autorização e acesso', function (): void {
    it('nega com 403 FORBIDDEN quem tem só uma das duas permissões', function (Closure $actor, string $method, string $uri): void {
        Queue::fake();
        Passport::actingAs($actor->call($this));

        $response = $method === 'post'
            ? $this->post($uri, ['file' => ClientImportCsv::upload([ClientImportCsv::row(1)])], ['Accept' => 'application/json'])
            : $this->getJson($uri);

        $response->assertForbidden()->assertJsonPath('code', 'FORBIDDEN');

        expect(clientImportHttpCount())->toBe(0);
    })->with([
        'recepção, sem settings.manage-clinic' => [fn (): User => ClientImportCsv::member($this->clinic, 'receptionist')],
        'papel com settings.manage-clinic e sem patients.create' => [function (): User {
            Role::query()->where('clinic_id', $this->clinic->id)->where('name', 'admin')->sole()
                ->revokePermissionTo('patients.create');

            return $this->admin->fresh();
        }],
    ])->with([
        'POST' => ['post', CLIENT_IMPORT_HTTP_URL],
        'GET latest' => ['get', CLIENT_IMPORT_HTTP_URL.'/latest'],
        'GET modelo' => ['get', '/api/v1/clients/import/template'],
        'GET rows' => ['get', CLIENT_IMPORT_HTTP_URL.'/'.CLIENT_IMPORT_HTTP_ANY_ID.'/rows'],
        'POST preview' => ['post', CLIENT_IMPORT_HTTP_URL.'/'.CLIENT_IMPORT_HTTP_ANY_ID.'/preview'],
        'POST confirm' => ['post', CLIENT_IMPORT_HTTP_URL.'/'.CLIENT_IMPORT_HTTP_ANY_ID.'/confirm'],
    ]);

    it('responde 404 NOT_FOUND ao pedido de outra pessoa, da mesma clínica ou de outra, e ao id inexistente, sem refazer a análise nem importar', function (Closure $scenario, string $method, string $suffix): void {
        Queue::fake();
        [$caller, $id] = $scenario->call($this);
        Passport::actingAs($caller);

        $this->json($method, CLIENT_IMPORT_HTTP_URL."/{$id}{$suffix}", ['default_gender' => 'female'])
            ->assertNotFound()
            ->assertJsonPath('code', 'NOT_FOUND')
            ->assertJsonMissingPath('data');

        expect(ClientImport::query()->withoutGlobalScope('tenant')->where('status', '!=', 'analyzed')->exists())->toBeFalse()
            ->and(ClientImport::query()->withoutGlobalScope('tenant')->whereNotNull('default_gender')->exists())->toBeFalse();

        Queue::assertNothingPushed();
    })->with([
        'colega da mesma clínica' => [fn (): array => [$this->admin, clientImportHttpRequestedBy($this->owner)->id]],
        'usuário de outra clínica' => [fn (): array => [$this->foreignAdmin, clientImportHttpRequestedBy($this->owner)->id]],
        'id inexistente' => [fn (): array => [$this->owner, (string) Str::uuid()]],
        'id que não é uuid' => [fn (): array => [$this->owner, 'nao-e-uuid']],
    ])->with([
        'GET do pedido' => ['GET', ''],
        'GET das linhas' => ['GET', '/rows'],
        'POST da nova análise' => ['POST', '/preview'],
        'POST da confirmação' => ['POST', '/confirm'],
    ]);

    it('recusa o pedido com TRIAL_EXPIRED na clínica sem escrita e mantém as consultas liberadas', function (): void {
        Queue::fake();
        $clinic = Clinic::factory()->trialExpired()->create();
        $owner = ClientImportCsv::member($clinic, 'owner');
        $previous = clientImportHttpRequestedBy($owner);
        Passport::actingAs($owner);

        $this->post(CLIENT_IMPORT_HTTP_URL, ['file' => ClientImportCsv::upload([ClientImportCsv::row(1)])], ['Accept' => 'application/json'])
            ->assertForbidden()
            ->assertJsonPath('code', 'TRIAL_EXPIRED');

        $this->getJson(CLIENT_IMPORT_HTTP_URL.'/latest')->assertOk()->assertJsonPath('data.id', $previous->id);
        $this->getJson(CLIENT_IMPORT_HTTP_URL."/{$previous->id}")->assertOk()->assertJsonPath('data.id', $previous->id);
        $this->getJson(CLIENT_IMPORT_HTTP_URL."/{$previous->id}/rows")->assertOk();
        $this->get('/api/v1/clients/import/template')->assertOk();

        $this->postJson(CLIENT_IMPORT_HTTP_URL."/{$previous->id}/preview")
            ->assertForbidden()
            ->assertJsonPath('code', 'TRIAL_EXPIRED');

        $this->postJson(CLIENT_IMPORT_HTTP_URL."/{$previous->id}/confirm")
            ->assertForbidden()
            ->assertJsonPath('code', 'TRIAL_EXPIRED');

        expect(ClientImport::query()->count())->toBe(1)
            ->and($previous->fresh()->status->value)->toBe('analyzed');
    });

    it('recusa o modelo com CLINIC_ACCESS_BLOCKED na clínica bloqueada', function (): void {
        $clinic = Clinic::factory()->create();
        ClinicSubscription::factory()
            ->until(now()->subDays(40))
            ->create(['clinic_id' => $clinic->id, 'current_period_start' => now()->subDays(70)]);
        Passport::actingAs(ClientImportCsv::member($clinic, 'owner'));

        $this->get('/api/v1/clients/import/template')
            ->assertForbidden()
            ->assertJsonPath('code', 'CLINIC_ACCESS_BLOCKED');
    });
});

describe('GET /api/v1/clients/imports/latest', function (): void {
    it('devolve o pedido mais recente de quem chama, ignorando o vencido e os mais novos de colega e de outra clínica', function (): void {
        $this->travelTo(CarbonImmutable::parse(CLIENT_IMPORT_HTTP_NOW, 'UTC')->subHours(3));
        clientImportHttpRequestedBy($this->admin);
        $this->travelTo(CarbonImmutable::parse(CLIENT_IMPORT_HTTP_NOW, 'UTC')->subHour());
        $mine = clientImportHttpRequestedBy($this->admin);
        $this->travelTo(CarbonImmutable::parse(CLIENT_IMPORT_HTTP_NOW, 'UTC')->subMinutes(10));
        clientImportHttpRequestedBy($this->owner);
        clientImportHttpRequestedBy($this->foreignAdmin);
        $this->travelTo(CarbonImmutable::parse(CLIENT_IMPORT_HTTP_NOW, 'UTC'));

        Passport::actingAs($this->admin);

        expect($this->getJson(CLIENT_IMPORT_HTTP_URL.'/latest')->assertOk()->json('data.id'))->toBe($mine->id);
    });

    it('devolve data null quando o único pedido de quem chama tem mais de 24 horas, mesmo havendo pedido recente de colega', function (): void {
        $this->travelTo(CarbonImmutable::parse(CLIENT_IMPORT_HTTP_NOW, 'UTC')->subHours(25));
        clientImportHttpRequestedBy($this->admin, ['expires_at' => now()->addDay()]);
        $this->travelTo(CarbonImmutable::parse(CLIENT_IMPORT_HTTP_NOW, 'UTC'));
        clientImportHttpRequestedBy($this->owner);

        Passport::actingAs($this->admin);

        $this->getJson(CLIENT_IMPORT_HTTP_URL.'/latest')->assertOk()->assertExactJson(['data' => null]);
    });
});
