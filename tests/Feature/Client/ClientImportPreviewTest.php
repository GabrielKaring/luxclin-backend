<?php

declare(strict_types=1);

use App\Jobs\AnalyzeClientImportChunk;
use App\Models\ClientImport;
use App\Models\ClientImportRow;
use App\Models\Clinic;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Laravel\Passport\Passport;
use Tests\Support\ClientImportCsv;

uses(RefreshDatabase::class);

const CLIENT_IMPORT_PREVIEW_NOW = '2026-11-03 15:00:00';

const CLIENT_IMPORT_PREVIEW_URL = '/api/v1/clients/imports';

const CLIENT_IMPORT_PREVIEW_UNMAPPED_HEADER = ['Nome completo', 'CPF', 'Data de nascimento', 'Contato'];

const CLIENT_IMPORT_PREVIEW_FULL_MAPPING = ['full_name' => 0, 'cpf' => 1, 'birth_date' => 2, 'phone' => 3];

const CLIENT_IMPORT_PREVIEW_AUTOMATIC_MAPPING = [
    'full_name' => 0, 'cpf' => 1, 'birth_date' => 2, 'phone' => 3, 'email' => 4,
    'gender' => 5, 'guardian_name' => 6, 'guardian_cpf' => 7, 'notes' => 8,
];

/**
 * @param  list<list<string>>  $rows
 * @param  list<string>  $header
 * @param  array<string, mixed>  $extra
 */
function clientImportPreviewUpload(User $actor, array $rows, array $header = ClientImportCsv::HEADER, array $extra = []): ClientImport
{
    Passport::actingAs($actor);

    $id = test()->post(CLIENT_IMPORT_PREVIEW_URL, ['file' => ClientImportCsv::upload($rows, $header), ...$extra], ['Accept' => 'application/json'])
        ->assertStatus(202)
        ->json('data.id');

    return ClientImport::query()->withoutGlobalScope('tenant')->findOrFail($id);
}

/**
 * @return list<string>
 */
function clientImportPreviewShortRow(int $seed): array
{
    return array_slice(ClientImportCsv::row($seed), 0, 4);
}

function clientImportPreviewOwnedBy(User $requester, array $attributes = []): ClientImport
{
    return ClientImport::factory()->create([
        'clinic_id' => $requester->clinic_id,
        'requested_by' => $requester->id,
        ...$attributes,
    ]);
}

function clientImportPreviewRowOf(ClientImport $import, int $line, array $attributes = []): ClientImportRow
{
    return ClientImportRow::factory()->create(['client_import_id' => $import->id, 'line' => $line, ...$attributes]);
}

function clientImportPreviewRowCount(ClientImport $import): int
{
    return ClientImportRow::query()->withoutGlobalScope('tenant')->where('client_import_id', $import->id)->count();
}

function clientImportPreviewRunAsWorker(AnalyzeClientImportChunk $job): void
{
    app('auth')->forgetGuards();

    app()->call([$job, 'handle']);
}

function clientImportPreviewLastJob(ClientImport $import): AnalyzeClientImportChunk
{
    return Queue::pushed(AnalyzeClientImportChunk::class, fn (AnalyzeClientImportChunk $job): bool => $job->clientImportId === $import->id)->last();
}

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse(CLIENT_IMPORT_PREVIEW_NOW, 'UTC'));

    Storage::fake(config('clinical.disk'));

    $this->clinic = Clinic::factory()->create();
    $this->owner = ClientImportCsv::member($this->clinic, 'owner');
    $this->admin = ClientImportCsv::member($this->clinic, 'admin');
});

describe('GET /api/v1/clients/imports/{id}/rows', function (): void {
    it('lista só as linhas do pedido, pela ordem do arquivo, no envelope paginado, com 50 por página por padrão e o tamanho pedido até 200', function (): void {
        $import = clientImportPreviewOwnedBy($this->admin);
        $other = clientImportPreviewOwnedBy($this->admin);
        foreach ([7, 3, 5] as $line) {
            clientImportPreviewRowOf($import, $line, ['values' => ["linha {$line}"]]);
        }
        clientImportPreviewRowOf($other, 4);
        Passport::actingAs($this->admin);

        $first = $this->getJson(CLIENT_IMPORT_PREVIEW_URL."/{$import->id}/rows")->assertOk();
        $second = $this->getJson(CLIENT_IMPORT_PREVIEW_URL."/{$import->id}/rows?per_page=2&page=2")->assertOk();

        expect(array_keys($first->json()))->toBe(['data', 'links', 'meta'])
            ->and(array_column($first->json('data'), 'line'))->toBe([3, 5, 7])
            ->and($first->json('data.0.values'))->toBe(['linha 3'])
            ->and($first->json('meta.per_page'))->toBe(50)
            ->and($first->json('meta.total'))->toBe(3)
            ->and(array_column($second->json('data'), 'line'))->toBe([7])
            ->and($second->json('meta.last_page'))->toBe(2);

        $this->getJson(CLIENT_IMPORT_PREVIEW_URL."/{$import->id}/rows?per_page=200")->assertOk()->assertJsonPath('meta.per_page', 200);
    });

    it('filtra pela situação e devolve cada linha com linha, situação, células, erros e avisos', function (): void {
        $invalid = ClientImportCsv::row(2, ['cpf' => '123.456']);
        $import = clientImportPreviewUpload($this->admin, [ClientImportCsv::row(1), $invalid, ClientImportCsv::row(3)]);

        $rejected = $this->getJson(CLIENT_IMPORT_PREVIEW_URL."/{$import->id}/rows?status=rejected")->assertOk()->json('data');
        $valid = $this->getJson(CLIENT_IMPORT_PREVIEW_URL."/{$import->id}/rows?status=valid")->assertOk()->json('data');

        expect($rejected)->toBe([[
            'line' => 3,
            'status' => 'rejected',
            'values' => $invalid,
            'errors' => [['column' => 1, 'header' => 'CPF', 'field' => 'cpf', 'value' => '123.456', 'message' => 'CPF: CPF inválido (123.456)']],
            'warnings' => [],
        ]])
            ->and(array_column($valid, 'line'))->toBe([2, 4]);
    });

    it('recusa com 422 a situação fora do contrato e a página acima de 200 linhas', function (string $query, string $field): void {
        $import = clientImportPreviewOwnedBy($this->admin);
        Passport::actingAs($this->admin);

        $this->getJson(CLIENT_IMPORT_PREVIEW_URL."/{$import->id}/rows?{$query}")
            ->assertUnprocessable()
            ->assertJsonPath('code', 'VALIDATION_ERROR')
            ->assertJsonStructure(['details' => [$field]]);
    })->with([
        'situação desconhecida' => ['status=aprovada', 'status'],
        '201 por página' => ['per_page=201', 'per_page'],
    ]);
});

describe('POST /api/v1/clients/imports/{id}/preview', function (): void {
    it('refaz a análise com a nova associação e o gênero padrão sobre o mesmo arquivo, sem mostrar linhas da análise anterior', function (): void {
        $import = clientImportPreviewUpload($this->admin, [clientImportPreviewShortRow(1), clientImportPreviewShortRow(2)], CLIENT_IMPORT_PREVIEW_UNMAPPED_HEADER);
        $disk = Storage::disk(config('clinical.disk'));
        $source = "clinics/{$this->clinic->id}/imports/clients/{$import->id}/source.csv";
        $content = $disk->get($source);

        $this->getJson(CLIENT_IMPORT_PREVIEW_URL."/{$import->id}")->assertJsonPath('data.totals.rejected', 2);

        Queue::fake();

        $data = $this->postJson(CLIENT_IMPORT_PREVIEW_URL."/{$import->id}/preview", [
            'mapping' => CLIENT_IMPORT_PREVIEW_FULL_MAPPING,
            'default_gender' => 'female',
        ])->assertStatus(202)->json('data');

        expect($data['status'])->toBe('analyzing')
            ->and($data['progress'])->toBe(['processed' => 0, 'total' => 2])
            ->and($data['totals'])->toBeNull()
            ->and($data['mapping'])->toBe(CLIENT_IMPORT_PREVIEW_FULL_MAPPING)
            ->and($data['default_gender'])->toBe('female');

        $this->getJson(CLIENT_IMPORT_PREVIEW_URL."/{$import->id}/rows")->assertOk()->assertJsonPath('data', []);

        clientImportPreviewRunAsWorker(clientImportPreviewLastJob($import));
        Passport::actingAs($this->admin);

        $this->getJson(CLIENT_IMPORT_PREVIEW_URL."/{$import->id}")
            ->assertJsonPath('data.status', 'analyzed')
            ->assertJsonPath('data.totals', ['rows' => 2, 'valid' => 2, 'duplicated' => 0, 'rejected' => 0]);

        expect(ClientImportRow::query()->where('client_import_id', $import->id)->pluck('payload')->pluck('gender')->all())->toBe(['female', 'female'])
            ->and($disk->allFiles())->toBe([$source])
            ->and($disk->get($source))->toBe($content);
    });

    it('aceita refazer a análise que falhou', function (): void {
        Queue::fake();
        $import = clientImportPreviewOwnedBy($this->admin, ['status' => 'analysis_failed', 'totals' => null]);
        clientImportPreviewRowOf($import, 2);
        Passport::actingAs($this->admin);

        $this->postJson(CLIENT_IMPORT_PREVIEW_URL."/{$import->id}/preview", ['mapping' => CLIENT_IMPORT_PREVIEW_FULL_MAPPING])
            ->assertStatus(202)
            ->assertJsonPath('data.status', 'analyzing');

        expect(clientImportPreviewRowCount($import))->toBe(0);

        Queue::assertPushed(AnalyzeClientImportChunk::class, 1);
    });

    it('sem mapping, volta à associação automática pelo cabeçalho', function (): void {
        $import = clientImportPreviewUpload($this->admin, [ClientImportCsv::row(1)], extra: ['mapping' => CLIENT_IMPORT_PREVIEW_FULL_MAPPING]);

        $this->getJson(CLIENT_IMPORT_PREVIEW_URL."/{$import->id}")->assertJsonPath('data.totals.rejected', 1);

        $this->postJson(CLIENT_IMPORT_PREVIEW_URL."/{$import->id}/preview")->assertStatus(202);

        $this->getJson(CLIENT_IMPORT_PREVIEW_URL."/{$import->id}")
            ->assertJsonPath('data.mapping', CLIENT_IMPORT_PREVIEW_AUTOMATIC_MAPPING)
            ->assertJsonPath('data.totals', ['rows' => 1, 'valid' => 1, 'duplicated' => 0, 'rejected' => 0]);
    });

    it('responde 409 RESOURCE_CONFLICT fora da prévia pronta ou falha e com outro pedido ativo na clínica, sem tocar a análise', function (Closure $scenario): void {
        Queue::fake();
        $import = $scenario->call($this);
        clientImportPreviewRowOf($import, 2);
        $before = $import->fresh();
        Passport::actingAs($this->admin);

        $this->postJson(CLIENT_IMPORT_PREVIEW_URL."/{$import->id}/preview", [
            'mapping' => ['full_name' => 3, 'cpf' => 2, 'birth_date' => 1, 'phone' => 0],
            'default_gender' => 'female',
        ])->assertConflict()->assertJsonPath('code', 'RESOURCE_CONFLICT');

        $after = $import->fresh();

        expect($after->status)->toBe($before->status)
            ->and($after->mapping)->toBe($before->mapping)
            ->and($after->default_gender)->toBeNull()
            ->and(clientImportPreviewRowCount($import))->toBe(1);

        Queue::assertNothingPushed();
    })->with([
        'em análise' => [fn (): ClientImport => clientImportPreviewOwnedBy($this->admin, ['status' => 'analyzing', 'totals' => null])],
        'em importação' => [fn (): ClientImport => clientImportPreviewOwnedBy($this->admin, ['status' => 'importing'])],
        'importação concluída' => [fn (): ClientImport => clientImportPreviewOwnedBy($this->admin, ['status' => 'completed'])],
        'importação falha' => [fn (): ClientImport => clientImportPreviewOwnedBy($this->admin, ['status' => 'import_failed'])],
        'pedido vencido' => [fn (): ClientImport => clientImportPreviewOwnedBy($this->admin, ['expires_at' => now()->subMinute()])],
        'colega com pedido em importação' => [function (): ClientImport {
            clientImportPreviewOwnedBy($this->owner, ['status' => 'importing']);

            return clientImportPreviewOwnedBy($this->admin);
        }],
    ]);

    it('recusa com 422 a associação enviada incompleta, fora do arquivo ou repetida e o gênero padrão inválido, sem tocar a análise', function (array $body, string $field): void {
        Queue::fake();
        $import = clientImportPreviewOwnedBy($this->admin);
        clientImportPreviewRowOf($import, 2);
        Passport::actingAs($this->admin);

        $this->postJson(CLIENT_IMPORT_PREVIEW_URL."/{$import->id}/preview", $body)
            ->assertUnprocessable()
            ->assertJsonPath('code', 'VALIDATION_ERROR')
            ->assertJsonStructure(['details' => [$field]]);

        expect($import->fresh()->status->value)->toBe('analyzed')
            ->and(clientImportPreviewRowCount($import))->toBe(1);

        Queue::assertNothingPushed();
    })->with([
        'Telefone sem coluna' => [['mapping' => ['full_name' => 0, 'cpf' => 1, 'birth_date' => 2]], 'mapping'],
        'índice fora do arquivo' => [['mapping' => [...CLIENT_IMPORT_PREVIEW_FULL_MAPPING, 'phone' => 4]], 'mapping'],
        'a mesma coluna em dois campos' => [['mapping' => [...CLIENT_IMPORT_PREVIEW_FULL_MAPPING, 'notes' => 3]], 'mapping'],
        'gênero padrão fora de male, female e other' => [['mapping' => CLIENT_IMPORT_PREVIEW_FULL_MAPPING, 'default_gender' => 'feminino'], 'default_gender'],
    ]);

    it('recusa a 11ª nova análise do mesmo usuário no minuto com 429 TOO_MANY_REQUESTS', function (): void {
        Queue::fake();
        $import = clientImportPreviewOwnedBy($this->admin);
        Passport::actingAs($this->admin);

        foreach (range(1, 10) as $_) {
            ClientImport::query()->whereKey($import->id)->update(['status' => 'analyzed']);

            $this->postJson(CLIENT_IMPORT_PREVIEW_URL."/{$import->id}/preview")->assertStatus(202);
        }

        ClientImport::query()->whereKey($import->id)->update(['status' => 'analyzed']);

        $this->postJson(CLIENT_IMPORT_PREVIEW_URL."/{$import->id}/preview")
            ->assertTooManyRequests()
            ->assertJsonPath('code', 'TOO_MANY_REQUESTS');

        Queue::assertPushed(AnalyzeClientImportChunk::class, 10);
    });
});

describe('lote de uma análise anterior', function (): void {
    it('não grava linhas, não mexe no progresso nem leva a nova análise a analysis_failed', function (): void {
        Queue::fake();
        $import = clientImportPreviewUpload($this->admin, [ClientImportCsv::row(1), ClientImportCsv::row(2)]);
        $stale = clientImportPreviewLastJob($import);
        clientImportPreviewRunAsWorker($stale);

        Passport::actingAs($this->admin);
        $this->postJson(CLIENT_IMPORT_PREVIEW_URL."/{$import->id}/preview", ['default_gender' => 'female'])->assertStatus(202);
        $current = clientImportPreviewLastJob($import);

        clientImportPreviewRunAsWorker($stale);
        $stale->failed(new RuntimeException('tentativas esgotadas'));

        expect($import->fresh()->status->value)->toBe('analyzing')
            ->and($import->fresh()->processed_rows)->toBe(0)
            ->and(clientImportPreviewRowCount($import))->toBe(0);

        clientImportPreviewRunAsWorker($current);

        expect($import->fresh()->status->value)->toBe('analyzed')
            ->and($import->fresh()->totals)->toBe(['rows' => 2, 'valid' => 2, 'duplicated' => 0, 'rejected' => 0]);
    });

    it('não grava as linhas que leu quando a nova análise começa antes de ele terminar', function (): void {
        Queue::fake();
        $import = clientImportPreviewUpload($this->admin, [ClientImportCsv::row(1)]);
        $stale = clientImportPreviewLastJob($import);
        $restarted = false;

        DB::connection()->beforeExecuting(function (string $query) use (&$restarted, $import): void {
            if ($restarted || ! str_contains($query, 'from "client_imports"') || ! str_contains($query, 'for update')) {
                return;
            }

            $restarted = true;

            DB::table('client_imports')->where('id', $import->id)->update(['analysis_generation' => 2]);
        });

        clientImportPreviewRunAsWorker($stale);

        expect($restarted)->toBeTrue()
            ->and($import->fresh()->status->value)->toBe('analyzing')
            ->and($import->fresh()->processed_rows)->toBe(0)
            ->and(clientImportPreviewRowCount($import))->toBe(0);
    });
});
