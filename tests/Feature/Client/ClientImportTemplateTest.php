<?php

declare(strict_types=1);

use App\Models\Clinic;
use App\Models\User;
use App\Services\Client\ClientExportService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\ClientImportCsv;

uses(RefreshDatabase::class);

const CLIENT_IMPORT_TEMPLATE_NOW = '2026-11-03 15:00:00';

const CLIENT_IMPORT_TEMPLATE_URL = '/api/v1/clients/import/template';

const CLIENT_IMPORT_TEMPLATE_IMPORTS_URL = '/api/v1/clients/imports';

const CLIENT_IMPORT_TEMPLATE_HEADER = ['Nome completo', 'CPF', 'Data de nascimento', 'Telefone', 'E-mail', 'Gênero', 'Responsável', 'CPF do responsável', 'Observações'];

const CLIENT_IMPORT_TEMPLATE_FIELDS = ['full_name', 'cpf', 'birth_date', 'phone', 'email', 'gender', 'guardian_name', 'guardian_cpf', 'notes'];

const CLIENT_IMPORT_TEMPLATE_EXAMPLE_ERROR = 'Linha de exemplo do modelo: apague antes de importar';

const CLIENT_IMPORT_TEMPLATE_MASKED_CPF = '/^\d{3}\.\d{3}\.\d{3}-\d{2}$/';

const CLIENT_IMPORT_TEMPLATE_MASKED_PHONE = '/^\(\d{2}\) \d{4,5}-\d{4}$/';

function clientImportTemplateContent(User $actor): string
{
    Passport::actingAs($actor);

    return test()->get(CLIENT_IMPORT_TEMPLATE_URL)->assertOk()->getContent();
}

/**
 * @return list<list<string>>
 */
function clientImportTemplateLines(string $content): array
{
    $lines = explode("\r\n", rtrim(substr($content, 3), "\r\n"));

    return array_map(static fn (string $line): array => str_getcsv($line, ';', '"', ''), $lines);
}

/**
 * @return array{id: string, columns: list<array<string, mixed>>, totals: array<string, int>, rows: list<array<string, mixed>>}
 */
function clientImportTemplateAnalyzed(User $actor, string $content): array
{
    Passport::actingAs($actor);

    $data = test()->post(CLIENT_IMPORT_TEMPLATE_IMPORTS_URL, ['file' => UploadedFile::fake()->createWithContent('pacientes.csv', $content)], ['Accept' => 'application/json'])
        ->assertStatus(202)
        ->json('data');
    $shown = test()->getJson(CLIENT_IMPORT_TEMPLATE_IMPORTS_URL."/{$data['id']}")->assertOk()->json('data');

    expect($shown['status'])->toBe('analyzed');

    return [
        ...$shown,
        'rows' => test()->getJson(CLIENT_IMPORT_TEMPLATE_IMPORTS_URL."/{$data['id']}/rows")->assertOk()->json('data'),
    ];
}

function clientImportTemplateMasked(string $cpf): string
{
    return preg_replace('/^(\d{3})(\d{3})(\d{3})(\d{2})$/', '$1.$2.$3-$4', $cpf);
}

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse(CLIENT_IMPORT_TEMPLATE_NOW, 'UTC'));
    Storage::fake(config('clinical.disk'));

    $this->clinic = Clinic::factory()->create();
    $this->admin = ClientImportCsv::member($this->clinic, 'admin');
});

describe('GET /api/v1/clients/import/template', function (): void {
    it('entrega como anexo um CSV com BOM, ponto e vírgula e CRLF, com o cabeçalho na ordem da exportação e três exemplos mascarados: adulto completo, menor com responsável e paciente sem e-mail', function (): void {
        Passport::actingAs($this->admin);

        $response = $this->get(CLIENT_IMPORT_TEMPLATE_URL)->assertOk();
        $content = $response->getContent();

        expect($response->headers->get('Content-Type'))->toBe('text/csv; charset=utf-8')
            ->and($response->headers->get('Content-Disposition'))->toBe('attachment; filename=modelo-importacao-pacientes.csv')
            ->and($content)->toStartWith("\u{FEFF}")
            ->and($content)->toEndWith("\r\n")
            ->and(str_replace("\r\n", '', $content))->not->toContain("\n");

        $lines = clientImportTemplateLines($content);
        $header = $lines[0];
        $examples = array_map(static fn (array $cells): array => array_combine($header, $cells), array_slice($lines, 1));
        [$adult, $minor, $withoutEmail] = $examples;

        expect($header)->toBe(CLIENT_IMPORT_TEMPLATE_HEADER)
            ->and($examples)->toHaveCount(3);

        foreach ($examples as $example) {
            expect($example['CPF'])->toMatch(CLIENT_IMPORT_TEMPLATE_MASKED_CPF)
                ->and($example['Telefone'])->toMatch(CLIENT_IMPORT_TEMPLATE_MASKED_PHONE);
        }

        expect(CarbonImmutable::createFromFormat('d/m/Y', $adult['Data de nascimento'])->age)->toBeGreaterThanOrEqual(18)
            ->and($adult['E-mail'])->not->toBe('')
            ->and(CarbonImmutable::createFromFormat('d/m/Y', $minor['Data de nascimento'])->age)->toBeLessThan(18)
            ->and($minor['Responsável'])->not->toBe('')
            ->and($minor['CPF do responsável'])->toMatch(CLIENT_IMPORT_TEMPLATE_MASKED_CPF)
            ->and($withoutEmail['E-mail'])->toBe('');
    });

    it('reenviado sem mudança, associa as nove colunas e recusa cada exemplo só como linha de exemplo do modelo', function (): void {
        $analyzed = clientImportTemplateAnalyzed($this->admin, clientImportTemplateContent($this->admin));

        expect(array_column($analyzed['columns'], 'field'))->toBe(CLIENT_IMPORT_TEMPLATE_FIELDS)
            ->and($analyzed['totals'])->toBe(['rows' => 3, 'valid' => 0, 'duplicated' => 0, 'rejected' => 3])
            ->and($analyzed['rows'])->toHaveCount(3);

        foreach ($analyzed['rows'] as $row) {
            expect($row['status'])->toBe('rejected')
                ->and(array_column($row['errors'], 'message'))->toBe([CLIENT_IMPORT_TEMPLATE_EXAMPLE_ERROR]);
        }
    });

    it('com os CPFs dos exemplos trocados por CPFs reais, deixa as três linhas válidas', function (): void {
        $content = clientImportTemplateContent($this->admin);
        $exampleCpfs = array_unique(array_column(array_slice(clientImportTemplateLines($content), 1), 1));
        $realCpfs = array_map(static fn (int $seed): string => clientImportTemplateMasked(ClientImportCsv::cpf($seed)), range(1, count($exampleCpfs)));

        $analyzed = clientImportTemplateAnalyzed($this->admin, str_replace($exampleCpfs, $realCpfs, $content));

        expect($exampleCpfs)->toHaveCount(3)
            ->and($analyzed['totals'])->toBe(['rows' => 3, 'valid' => 3, 'duplicated' => 0, 'rejected' => 0])
            ->and(array_column($analyzed['rows'], 'errors'))->toBe([[], [], []]);
    });
});

describe('arquivo da exportação da lista de pacientes', function (): void {
    it('reimporta numa clínica vazia o CSV gerado pela exportação, com todas as linhas válidas e os pacientes gravados com os mesmos dados', function (): void {
        $owner = ClientImportCsv::member($this->clinic, 'owner');
        app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);
        $patients = [
            ['name' => 'Maria Souza', 'cpf' => ClientImportCsv::cpf(1), 'birth_date' => '1990-05-20', 'phone' => '(48) 99999-0000', 'email' => 'maria@exemplo.com', 'gender' => 'female'],
            ['name' => 'Pedro Souza', 'cpf' => ClientImportCsv::cpf(2), 'birth_date' => '2015-01-10', 'phone' => '(48) 3333-4444', 'email' => null, 'gender' => 'male', 'guardian_name' => 'Maria Souza', 'guardian_cpf' => ClientImportCsv::cpf(1)],
            ['name' => 'Ana Lima', 'cpf' => ClientImportCsv::cpf(3), 'birth_date' => '1975-12-01', 'phone' => '(11) 98888-7777', 'email' => null, 'gender' => 'other'],
        ];
        foreach ($patients as $attributes) {
            User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true, ...$attributes])->assignRole('client');
        }
        $export = app(ClientExportService::class)->request($owner)->fresh();
        $exported = Storage::disk(config('clinical.disk'))->get("clinics/{$this->clinic->id}/exports/clients/{$export->id}.csv");

        $emptyClinic = Clinic::factory()->create();
        $emptyOwner = ClientImportCsv::member($emptyClinic, 'owner');
        $analyzed = clientImportTemplateAnalyzed($emptyOwner, $exported);

        expect($analyzed['totals'])->toBe(['rows' => 3, 'valid' => 3, 'duplicated' => 0, 'rejected' => 0]);

        $this->postJson(CLIENT_IMPORT_TEMPLATE_IMPORTS_URL."/{$analyzed['id']}/confirm")->assertStatus(202);

        foreach ($patients as $expected) {
            $imported = User::query()->withoutGlobalScopes()->where('clinic_id', $emptyClinic->id)->where('cpf', $expected['cpf'])->sole();

            expect($imported->name)->toBe($expected['name'])
                ->and($imported->birth_date->format('Y-m-d'))->toBe($expected['birth_date'])
                ->and($imported->phone)->toBe($expected['phone'])
                ->and($imported->gender->value)->toBe($expected['gender'])
                ->and($imported->guardian_cpf)->toBe($expected['guardian_cpf'] ?? null);
        }
    });
});
