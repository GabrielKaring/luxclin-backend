<?php

declare(strict_types=1);

use App\Enums\ClientExportStatus;
use App\Enums\ClientImportStatus;
use App\Models\ClientExport;
use App\Models\ClientImport;
use App\Models\Clinic;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Passport\Passport;
use Tests\Support\ClientImportCsv;

uses(RefreshDatabase::class);

const CLIENT_CSV_PRESIGNED_ENDPOINT = 'http://127.0.0.1:1';

const CLIENT_CSV_PRESIGNED_BUCKET = 'luxclin-clinical';

const CLIENT_CSV_PRESIGNED_KEY = 'chave-de-teste';

const CLIENT_CSV_PRESIGNED_REQUESTED_AT_UTC = '2026-11-04 01:30:00';

const CLIENT_CSV_PRESIGNED_TTL_SECONDS = 900;

beforeEach(function (): void {
    config([
        'clinical.disk' => 'clinical',
        'filesystems.disks.clinical' => [
            'driver' => 's3',
            'key' => CLIENT_CSV_PRESIGNED_KEY,
            'secret' => 'segredo-de-teste',
            'region' => 'auto',
            'bucket' => CLIENT_CSV_PRESIGNED_BUCKET,
            'endpoint' => CLIENT_CSV_PRESIGNED_ENDPOINT,
            'use_path_style_endpoint' => true,
            'visibility' => 'private',
            'throw' => true,
        ],
    ]);
    Storage::forgetDisk('clinical');

    $this->clinic = Clinic::factory()->create(['timezone' => 'America/Sao_Paulo']);
    $this->admin = ClientImportCsv::member($this->clinic, 'admin');
});

it('entrega o CSV do R2 por URL pré-assinada de 15 minutos, forçando download com o nome pela data do pedido no fuso da clínica', function (Closure $scenario): void {
    [$uri, $urlField, $objectPath, $fileName] = $scenario->call($this);
    Passport::actingAs($this->admin);

    $url = $this->getJson($uri)->assertOk()->json($urlField);
    $parts = parse_url($url);
    parse_str($parts['query'], $query);

    expect("{$parts['scheme']}://{$parts['host']}:{$parts['port']}")->toBe(CLIENT_CSV_PRESIGNED_ENDPOINT)
        ->and($parts['path'])->toBe('/'.CLIENT_CSV_PRESIGNED_BUCKET.'/'.$objectPath)
        ->and($query['X-Amz-Credential'])->toStartWith(CLIENT_CSV_PRESIGNED_KEY.'/')
        ->and($query['X-Amz-Signature'])->toMatch('/^[0-9a-f]{64}$/')
        ->and((int) $query['X-Amz-Expires'])->toBeGreaterThan(CLIENT_CSV_PRESIGNED_TTL_SECONDS - 10)->toBeLessThanOrEqual(CLIENT_CSV_PRESIGNED_TTL_SECONDS)
        ->and($query['response-content-disposition'])->toBe("attachment; filename={$fileName}")
        ->and($query['response-content-type'])->toBe('text/csv; charset=utf-8');
})->with([
    'relatório das recusadas da importação' => [function (): array {
        $import = ClientImport::factory()->create([
            'clinic_id' => $this->clinic->id,
            'requested_by' => $this->admin->id,
            'status' => ClientImportStatus::Completed,
            'result' => ['imported' => 1, 'duplicated' => 0, 'rejected' => 1],
        ]);
        ClientImport::query()->withoutGlobalScope('tenant')->whereKey($import->id)->update(['created_at' => CLIENT_CSV_PRESIGNED_REQUESTED_AT_UTC]);

        return ["/api/v1/clients/imports/{$import->id}", 'data.report_url', "clinics/{$this->clinic->id}/imports/clients/{$import->id}/report.csv", 'pacientes-recusados-2026-11-03.csv'];
    }],
    'exportação da lista de pacientes' => [function (): array {
        $export = ClientExport::factory()->create([
            'clinic_id' => $this->clinic->id,
            'requested_by' => $this->admin->id,
            'status' => ClientExportStatus::Ready,
            'row_count' => 1,
        ]);
        $path = "clinics/{$this->clinic->id}/exports/clients/{$export->id}.csv";
        ClientExport::query()->withoutGlobalScope('tenant')->whereKey($export->id)->update(['path' => $path, 'created_at' => CLIENT_CSV_PRESIGNED_REQUESTED_AT_UTC]);

        return ["/api/v1/clients/exports/{$export->id}", 'data.download_url', $path, 'pacientes-2026-11-03.csv'];
    }],
]);
