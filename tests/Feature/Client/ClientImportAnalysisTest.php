<?php

declare(strict_types=1);

use App\Jobs\AnalyzeClientImportChunk;
use App\Models\ClientImport;
use App\Models\ClientImportRow;
use App\Models\Clinic;
use App\Models\User;
use App\Support\ClientImportTemplate;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Passport\Passport;
use Tests\Support\ClientImportCsv;

uses(RefreshDatabase::class);

const CLIENT_IMPORT_ANALYSIS_NOW = '2026-11-03 15:00:00';

const CLIENT_IMPORT_ANALYSIS_URL = '/api/v1/clients/imports';

/**
 * @param  list<list<string>>  $rows
 * @param  array<string, mixed>  $extra
 */
function clientImportAnalyze(User $actor, array $rows, array $extra = []): ClientImport
{
    Passport::actingAs($actor);

    $id = test()->post(CLIENT_IMPORT_ANALYSIS_URL, ['file' => ClientImportCsv::upload($rows), ...$extra], ['Accept' => 'application/json'])
        ->assertStatus(202)
        ->json('data.id');

    return ClientImport::query()->withoutGlobalScope('tenant')->findOrFail($id);
}

function clientImportRowAt(ClientImport $import, int $line): ClientImportRow
{
    return ClientImportRow::query()->withoutGlobalScope('tenant')
        ->where('client_import_id', $import->id)
        ->where('line', $line)
        ->sole();
}

function clientImportRunChunkAsWorker(string $clinicId, string $importId, int $fromLine, int $generation = 1): void
{
    app('auth')->forgetGuards();

    app()->call([new AnalyzeClientImportChunk($clinicId, $importId, $generation, $fromLine), 'handle']);
}

function clientImportPatient(Clinic $clinic, string $cpf, array $attributes = []): User
{
    return User::factory()->create([
        'clinic_id' => $clinic->id,
        'cpf' => $cpf,
        'birth_date' => '1990-01-01',
        'phone' => '48999990000',
        'gender' => 'female',
        ...$attributes,
    ]);
}

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse(CLIENT_IMPORT_ANALYSIS_NOW, 'UTC'));

    Storage::fake(config('clinical.disk'));

    $this->clinic = Clinic::factory()->create();
    $this->otherClinic = Clinic::factory()->create();
    $this->admin = ClientImportCsv::member($this->clinic, 'admin');
});

describe('problemas por campo', function (): void {
    it('recusa a linha com o problema no formato do contrato, apontando coluna, cabeçalho, campo e valor', function (array $overrides, string $field, ?string $message): void {
        $import = clientImportAnalyze($this->admin, [ClientImportCsv::row(1, $overrides)]);

        $row = clientImportRowAt($import, 2);
        $index = array_search(
            $field,
            ['full_name', 'cpf', 'birth_date', 'phone', 'email', 'gender', 'guardian_name', 'guardian_cpf', 'notes'],
            true,
        );
        $problem = collect($row->errors)->firstWhere('field', $field);

        expect($row->status->value)->toBe('rejected')
            ->and($problem)->not->toBeNull()
            ->and($problem['column'])->toBe($index)
            ->and($problem['header'])->toBe(ClientImportCsv::HEADER[$index])
            ->and($problem['value'])->toBe(($overrides[$field] ?? '') !== '' ? $overrides[$field] : null)
            ->and($problem['message'])->toStartWith(ClientImportCsv::HEADER[$index].': ');

        if ($message !== null) {
            expect($problem['message'])->toBe($message);
        }
    })->with([
        'CPF inválido' => [['cpf' => '123.456'], 'cpf', 'CPF: CPF inválido (123.456)'],
        'data de nascimento futura' => [['birth_date' => '10/05/2030'], 'birth_date', null],
        'data de nascimento com ano de 2 dígitos' => [['birth_date' => '10/05/90'], 'birth_date', null],
        'telefone que não normaliza' => [['phone' => '1234'], 'phone', 'Telefone: inválido'],
        'telefone em notação científica' => [['phone' => '4,89999E+10'], 'phone', 'Telefone: inválido'],
        'e-mail inválido' => [['email' => 'maria@'], 'email', null],
        'gênero ausente sem gênero padrão' => [['gender' => ''], 'gender', 'Gênero: ausente'],
        'CPF do responsável inválido' => [['guardian_name' => 'Joana', 'guardian_cpf' => '111.111.111-12'], 'guardian_cpf', null],
        'observações acima de 1000 caracteres' => [['notes' => str_repeat('a', 1001)], 'notes', null],
    ]);

    it('recusa o menor de 18 anos sem responsável nos dois campos do responsável', function (): void {
        $import = clientImportAnalyze($this->admin, [ClientImportCsv::row(1, ['birth_date' => '10/05/2015'])]);

        $row = clientImportRowAt($import, 2);

        expect($row->status->value)->toBe('rejected')
            ->and(array_column($row->errors, 'field', 'column'))->toEqual([6 => 'guardian_name', 7 => 'guardian_cpf']);
    });

    it('aplica o gênero padrão à linha sem gênero', function (): void {
        $import = clientImportAnalyze($this->admin, [ClientImportCsv::row(1, ['gender' => ''])], ['default_gender' => 'female']);

        $row = clientImportRowAt($import, 2);

        expect($row->status->value)->toBe('valid')
            ->and($row->payload['gender'])->toBe('female');
    });

    it('recusa a linha de exemplo do modelo com o erro de linha inteira, mesmo com os outros campos válidos', function (): void {
        $import = clientImportAnalyze($this->admin, [ClientImportCsv::row(1, ['cpf' => ClientImportTemplate::EXAMPLE_CPFS[0]])]);

        $row = clientImportRowAt($import, 2);

        expect($row->status->value)->toBe('rejected')
            ->and($row->errors)->toBe([[
                'column' => null, 'header' => null, 'field' => null, 'value' => null,
                'message' => 'Linha de exemplo do modelo: apague antes de importar',
            ]]);
    });

    it('completa com zero à esquerda o CPF de 10 dígitos cortado pela planilha', function (): void {
        $cpf = ClientImportCsv::withCheckDigits('012345678');

        $import = clientImportAnalyze($this->admin, [ClientImportCsv::row(1, ['cpf' => ltrim($cpf, '0')])]);

        $row = clientImportRowAt($import, 2);

        expect(strlen(ltrim($cpf, '0')))->toBe(10)
            ->and($row->status->value)->toBe('valid')
            ->and($row->payload['cpf'])->toBe($cpf);
    });
});

describe('duplicidade e e-mail em uso', function (): void {
    it('marca como Já cadastrado o CPF de paciente da clínica, ativo ou excluído', function (): void {
        clientImportPatient($this->clinic, ClientImportCsv::cpf(1));
        clientImportPatient($this->clinic, ClientImportCsv::cpf(2))->delete();

        $import = clientImportAnalyze($this->admin, [ClientImportCsv::row(1), ClientImportCsv::row(2), ClientImportCsv::row(3)]);

        $alreadyRegistered = [['column' => null, 'header' => null, 'field' => null, 'value' => null, 'message' => 'Já cadastrado']];

        expect(clientImportRowAt($import, 2)->status->value)->toBe('duplicated')
            ->and(clientImportRowAt($import, 2)->errors)->toBe($alreadyRegistered)
            ->and(clientImportRowAt($import, 3)->status->value)->toBe('duplicated')
            ->and(clientImportRowAt($import, 3)->errors)->toBe($alreadyRegistered)
            ->and(clientImportRowAt($import, 4)->status->value)->toBe('valid')
            ->and($import->fresh()->totals)->toBe(['rows' => 3, 'valid' => 1, 'duplicated' => 2, 'rejected' => 0]);
    });

    it('mantém válida a linha com e-mail já em uso, tira o e-mail do que será gravado e avisa no campo', function (): void {
        clientImportPatient($this->otherClinic, ClientImportCsv::cpf(900), ['email' => 'maria@exemplo.com'])->delete();

        $import = clientImportAnalyze($this->admin, [ClientImportCsv::row(1, ['email' => 'Maria@Exemplo.com'])]);

        $row = clientImportRowAt($import, 2);

        expect($row->status->value)->toBe('valid')
            ->and($row->errors)->toBe([])
            ->and($row->payload['email'])->toBeNull()
            ->and($row->warnings)->toHaveCount(1)
            ->and($row->warnings[0]['field'])->toBe('email')
            ->and($row->warnings[0]['column'])->toBe(4)
            ->and($row->warnings[0]['value'])->toBe('Maria@Exemplo.com')
            ->and($row->warnings[0]['message'])->toStartWith('E-mail: ');
    });

    it('avisa o e-mail repetido no arquivo, também entre lotes, tirando-o das linhas seguintes, sem que a linha recusada reserve o e-mail', function (): void {
        $rows = [];

        foreach (range(1, 502) as $seed) {
            $rows[] = ClientImportCsv::row($seed);
        }

        $rows[0] = ClientImportCsv::row(1, ['email' => 'maria@exemplo.com', 'cpf' => '123.456']);
        $rows[1] = ClientImportCsv::row(2, ['email' => 'maria@exemplo.com']);
        $rows[2] = ClientImportCsv::row(3, ['email' => ' Maria@Exemplo.COM ']);
        $rows[501] = ClientImportCsv::row(502, ['email' => 'maria@exemplo.com']);

        $import = clientImportAnalyze($this->admin, $rows);

        $repeated = fn (string $value): array => [
            'column' => 4, 'header' => 'E-mail', 'field' => 'email', 'value' => $value,
            'message' => 'E-mail: repetido na linha 3; a paciente será cadastrada sem e-mail',
        ];

        expect(clientImportRowAt($import, 2)->status->value)->toBe('rejected')
            ->and(clientImportRowAt($import, 3)->status->value)->toBe('valid')
            ->and(clientImportRowAt($import, 3)->warnings)->toBe([])
            ->and(clientImportRowAt($import, 3)->payload['email'])->toBe('maria@exemplo.com')
            ->and(clientImportRowAt($import, 4)->status->value)->toBe('valid')
            ->and(clientImportRowAt($import, 4)->warnings)->toBe([$repeated('Maria@Exemplo.COM')])
            ->and(clientImportRowAt($import, 4)->payload['email'])->toBeNull()
            ->and(clientImportRowAt($import, 503)->status->value)->toBe('valid')
            ->and(clientImportRowAt($import, 503)->warnings)->toBe([$repeated('maria@exemplo.com')])
            ->and(clientImportRowAt($import, 503)->payload['email'])->toBeNull();
    });
});

describe('lotes e totais', function (): void {
    it('ignora a linha em branco no total e mantém a numeração física das linhas', function (): void {
        Passport::actingAs($this->admin);

        $content = implode("\r\n", [
            implode(';', ClientImportCsv::HEADER),
            implode(';', ClientImportCsv::row(1)),
            '',
            ';;;;;;;;',
            implode(';', ClientImportCsv::row(2)),
        ])."\r\n";
        $id = $this->post(CLIENT_IMPORT_ANALYSIS_URL, [
            'file' => UploadedFile::fake()->createWithContent('pacientes.csv', $content),
        ], ['Accept' => 'application/json'])->assertStatus(202)->json('data.id');

        $shown = $this->getJson(CLIENT_IMPORT_ANALYSIS_URL."/{$id}")->assertOk()->json('data');

        expect($shown['progress'])->toBe(['processed' => 2, 'total' => 2])
            ->and($shown['totals'])->toBe(['rows' => 2, 'valid' => 2, 'duplicated' => 0, 'rejected' => 0])
            ->and(ClientImportRow::query()->orderBy('line')->pluck('line')->all())->toBe([2, 5]);
    });

    it('analisa mais de 500 linhas em vários lotes e marca o CPF repetido entre lotes, preservando a primeira ocorrência', function (): void {
        $rows = [];

        foreach (range(1, 1201) as $seed) {
            $rows[] = ClientImportCsv::row($seed);
        }

        $rows[1098] = ClientImportCsv::row(1, ['full_name' => 'Repetida']);

        $import = clientImportAnalyze($this->admin, $rows);

        $shown = $this->getJson(CLIENT_IMPORT_ANALYSIS_URL."/{$import->id}")->assertOk()->json('data');

        expect($shown['status'])->toBe('analyzed')
            ->and($shown['progress'])->toBe(['processed' => 1201, 'total' => 1201])
            ->and($shown['totals'])->toBe(['rows' => 1201, 'valid' => 1200, 'duplicated' => 1, 'rejected' => 0])
            ->and(clientImportRowAt($import, 2)->status->value)->toBe('valid')
            ->and(clientImportRowAt($import, 1100)->status->value)->toBe('duplicated')
            ->and(clientImportRowAt($import, 1100)->errors)->toBe([[
                'column' => null, 'header' => null, 'field' => null, 'value' => null,
                'message' => 'CPF repetido na linha 2',
            ]]);
    });
});

describe('integridade da análise', function (): void {
    it('reexecutar um lote deixa as linhas idênticas, sem marcar a primeira ocorrência como repetida', function (): void {
        Queue::fake();

        $rows = [];

        foreach (range(1, 600) as $seed) {
            $rows[] = ClientImportCsv::row($seed);
        }

        $rows[299] = ClientImportCsv::row(1);

        $import = clientImportAnalyze($this->admin, $rows);

        $snapshot = fn (): array => ClientImportRow::query()->withoutGlobalScope('tenant')
            ->where('client_import_id', $import->id)
            ->orderBy('line')
            ->get(['line', 'values', 'cpf', 'payload', 'status', 'errors', 'warnings'])
            ->toArray();

        clientImportRunChunkAsWorker($import->clinic_id, $import->id, 1);
        $first = $snapshot();

        clientImportRunChunkAsWorker($import->clinic_id, $import->id, 1);

        expect($first)->toHaveCount(500)
            ->and($snapshot())->toBe($first)
            ->and(clientImportRowAt($import, 2)->status->value)->toBe('valid')
            ->and(clientImportRowAt($import, 301)->errors[0]['message'])->toBe('CPF repetido na linha 2');
    });

    it('encerra o lote sem ler o arquivo nem gravar linhas quando o pedido já foi analisado ou não existe', function (string $status, bool $exists): void {
        Queue::fake();
        $import = clientImportAnalyze($this->admin, [ClientImportCsv::row(1)]);
        ClientImport::query()->withoutGlobalScope('tenant')->whereKey($import->id)->update(['status' => $status]);
        Storage::disk(config('clinical.disk'))->deleteDirectory("clinics/{$this->clinic->id}/imports");

        clientImportRunChunkAsWorker($import->clinic_id, $exists ? $import->id : (string) Str::uuid7(), 1);

        expect($import->fresh()->status->value)->toBe($status)
            ->and(ClientImportRow::query()->withoutGlobalScope('tenant')->count())->toBe(0);
    })->with([
        'pedido já analisado' => ['analyzed', true],
        'id inexistente na clínica' => ['analyzing', false],
    ]);

    it('leva o pedido a analysis_failed quando o lote esgota as tentativas', function (): void {
        Queue::fake();
        $import = clientImportAnalyze($this->admin, [ClientImportCsv::row(1)]);
        Storage::disk(config('clinical.disk'))->deleteDirectory("clinics/{$this->clinic->id}/imports");

        $job = new AnalyzeClientImportChunk($import->clinic_id, $import->id, 1, 1);

        expect(fn () => clientImportRunChunkAsWorker($import->clinic_id, $import->id, 1))->toThrow(Exception::class);

        app('auth')->forgetGuards();
        $job->failed(new RuntimeException('arquivo sumiu'));

        Passport::actingAs($this->admin);

        $this->getJson(CLIENT_IMPORT_ANALYSIS_URL."/{$import->id}")->assertOk()->assertJsonPath('data.status', 'analysis_failed');
    });
});

describe('isolamento entre clínicas no worker', function (): void {
    it('sem usuário autenticado, grava as linhas na clínica do pedido e não toma CPF de paciente de outra clínica por já cadastrado', function (): void {
        Queue::fake();
        clientImportPatient($this->otherClinic, ClientImportCsv::cpf(1));

        $import = clientImportAnalyze($this->admin, [ClientImportCsv::row(1)]);

        clientImportRunChunkAsWorker($import->clinic_id, $import->id, 1);

        $row = clientImportRowAt($import, 2);

        expect($row->status->value)->toBe('valid')
            ->and($row->errors)->toBe([])
            ->and($row->clinic_id)->toBe($this->clinic->id);
    });

    it('não toca o pedido quando o lote chega com o id de outra clínica', function (): void {
        Queue::fake();
        $import = clientImportAnalyze($this->admin, [ClientImportCsv::row(1)]);

        clientImportRunChunkAsWorker($this->otherClinic->id, $import->id, 1);

        expect($import->fresh()->status->value)->toBe('analyzing')
            ->and(ClientImportRow::query()->withoutGlobalScope('tenant')->count())->toBe(0);
    });
});
