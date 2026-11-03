<?php

declare(strict_types=1);

use App\Enums\ClientImportRowStatus;
use App\Enums\ClientImportStatus;
use App\Events\ClientImportUpdated;
use App\Jobs\AnalyzeClientImportChunk;
use App\Jobs\ImportClientsChunk;
use App\Models\ClientImport;
use App\Models\ClientImportRow;
use App\Models\Clinic;
use App\Models\PendingFileDeletion;
use App\Models\User;
use App\Repositories\Contracts\ClinicPurgeRepositoryInterface;
use Carbon\CarbonImmutable;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Laravel\Passport\Passport;
use League\Flysystem\UnableToDeleteFile;
use Spatie\Activitylog\Models\Activity;
use Tests\Support\ClientImportCsv;
use Tests\Support\ClientImportWorker;

uses(RefreshDatabase::class);

const CLIENT_IMPORT_EXPIRY_NOW = '2026-11-03 15:00:00';

const CLIENT_IMPORT_EXPIRY_URL = '/api/v1/clients/imports';

const CLIENT_IMPORT_EXPIRY_MESSAGE = 'Esta importação venceu. Envie o arquivo de novo para importar.';

function clientImportExpiryAt(int $minutesAgo): CarbonImmutable
{
    return CarbonImmutable::parse(CLIENT_IMPORT_EXPIRY_NOW, 'UTC')->subMinutes($minutesAgo);
}

function clientImportExpirySource(ClientImport $import): string
{
    return "clinics/{$import->clinic_id}/imports/clients/{$import->id}/source.csv";
}

function clientImportExpiryReport(ClientImport $import): string
{
    return "clinics/{$import->clinic_id}/imports/clients/{$import->id}/report.csv";
}

function clientImportExpiryWithFiles(User $requester, ClientImportStatus $status, int $createdMinutesAgo, array $attributes = []): ClientImport
{
    test()->travelTo(clientImportExpiryAt($createdMinutesAgo));

    $import = ClientImport::factory()->create([
        'clinic_id' => $requester->clinic_id,
        'requested_by' => $requester->id,
        'status' => $status,
        ...$attributes,
    ]);
    ClientImportRow::factory()->create(['client_import_id' => $import->id, 'clinic_id' => $import->clinic_id, 'line' => 2]);

    $disk = Storage::disk(config('clinical.disk'));
    $disk->put(clientImportExpirySource($import), "Nome completo\r\n");
    $disk->put(clientImportExpiryReport($import), "Nome completo;Motivo\r\n");

    test()->travelTo(clientImportExpiryAt(0));

    return $import;
}

function clientImportExpiryWithOutcomes(ClientImport $import, ClientImportRowStatus ...$statuses): void
{
    foreach ($statuses as $offset => $status) {
        ClientImportRow::factory()->create([
            'client_import_id' => $import->id,
            'clinic_id' => $import->clinic_id,
            'line' => 3 + $offset,
            'status' => $status,
        ]);
    }
}

function clientImportExpiryAudits(): Collection
{
    return Activity::query()->where('description', 'client_import.expired')->get();
}

function clientImportExpiryRowCount(ClientImport $import): int
{
    return ClientImportRow::query()->withoutGlobalScope('tenant')->where('client_import_id', $import->id)->count();
}

function clientImportExpiryStatus(ClientImport $import): ClientImportStatus
{
    return ClientImport::query()->withoutGlobalScope('tenant')->findOrFail($import->id)->status;
}

function clientImportExpiryRequest(User $actor, array $rows): string
{
    Passport::actingAs($actor);

    return test()->post(CLIENT_IMPORT_EXPIRY_URL, ['file' => ClientImportCsv::upload($rows)], ['Accept' => 'application/json'])
        ->assertStatus(202)
        ->json('data.id');
}

function clientImportExpiryDiskRefusingDelete(): void
{
    $name = config('clinical.disk');
    $fake = Storage::disk($name);

    $disk = new class($fake->getDriver(), $fake->getAdapter(), $fake->getConfig()) extends FilesystemAdapter
    {
        // Falha como o disco clínico real, que tem `throw` ligado: lança em toda remoção, sem distinguir caminho.
        public function delete($paths)
        {
            throw UnableToDeleteFile::atLocation((string) current((array) $paths), 'disco indisponível');
        }
    };

    Storage::set($name, $disk);
}

function clientImportExpiryDiskBeforeReportPut(Closure $beforePut): void
{
    $name = config('clinical.disk');
    $fake = Storage::disk($name);

    $disk = new class($fake->getDriver(), $fake->getAdapter(), $fake->getConfig(), $beforePut) extends FilesystemAdapter
    {
        // Roda a expiração no mesmo processo, logo antes de o relatório ser gravado; a real vem do cron, em outro processo, e pode cair em qualquer ponto entre a leitura do pedido e a trava do desfecho.
        public function __construct($driver, $adapter, array $config, private readonly Closure $beforePut)
        {
            parent::__construct($driver, $adapter, $config);
        }

        public function put($path, $contents, $options = [])
        {
            if (str_ends_with($path, '/report.csv')) {
                ($this->beforePut)();
            }

            return parent::put($path, $contents, $options);
        }
    };

    Storage::set($name, $disk);
}

beforeEach(function (): void {
    $this->travelTo(clientImportExpiryAt(0));
    Storage::fake(config('clinical.disk'));

    $this->clinic = Clinic::factory()->create();
    $this->otherClinic = Clinic::factory()->create();
    $this->thirdClinic = Clinic::factory()->create();
    $this->admin = ClientImportCsv::member($this->clinic, 'admin');
    $this->foreignAdmin = ClientImportCsv::member($this->otherClinic, 'admin');
    $this->thirdAdmin = ClientImportCsv::member($this->thirdClinic, 'admin');
});

describe('clients:expire-imports', function (): void {
    it('expira os pedidos vencidos de todas as clínicas, inclusive o que ficou em importação com o lote morto, apagando linhas, arquivo enviado e relatório e avisando quem pediu', function (): void {
        Event::fake([ClientImportUpdated::class]);
        $disk = Storage::disk(config('clinical.disk'));
        $completed = clientImportExpiryWithFiles($this->admin, ClientImportStatus::Completed, 24 * 60 + 1);
        $deadImport = clientImportExpiryWithFiles($this->foreignAdmin, ClientImportStatus::Importing, 25, ['expires_at' => now()->subMinute()]);
        $fresh = clientImportExpiryWithFiles($this->admin, ClientImportStatus::Analyzed, 60);

        $this->artisan('clients:expire-imports')
            ->expectsOutputToContain('2 importação')
            ->assertSuccessful();

        foreach ([$completed, $deadImport] as $import) {
            expect(clientImportExpiryStatus($import))->toBe(ClientImportStatus::Expired)
                ->and(clientImportExpiryRowCount($import))->toBe(0);
            $disk->assertMissing([clientImportExpirySource($import), clientImportExpiryReport($import)]);

            Event::assertDispatched(ClientImportUpdated::class, fn (ClientImportUpdated $event): bool => $event->importId === $import->id
                && $event->requestedBy === $import->requested_by
                && $event->status === ClientImportStatus::Expired);
        }

        expect(clientImportExpiryStatus($fresh))->toBe(ClientImportStatus::Analyzed)
            ->and(clientImportExpiryRowCount($fresh))->toBe(1);
        $disk->assertExists([clientImportExpirySource($fresh), clientImportExpiryReport($fresh)]);
        Event::assertNotDispatched(ClientImportUpdated::class, fn (ClientImportUpdated $event): bool => $event->importId === $fresh->id);
    });

    it('expira antes das 24 horas o pedido em análise ou em importação sem progresso há mais de 30 minutos e mantém o que andou e o que já terminou a fase', function (): void {
        $stalledAnalysis = clientImportExpiryWithFiles($this->admin, ClientImportStatus::Analyzing, 31);
        $stalledImport = clientImportExpiryWithFiles($this->foreignAdmin, ClientImportStatus::Importing, 31);
        $moving = clientImportExpiryWithFiles($this->thirdAdmin, ClientImportStatus::Analyzing, 29);
        $idle = clientImportExpiryWithFiles($this->admin, ClientImportStatus::Analyzed, 120);

        $this->artisan('clients:expire-imports')
            ->expectsOutputToContain('2 importação')
            ->assertSuccessful();

        expect(clientImportExpiryStatus($stalledAnalysis))->toBe(ClientImportStatus::Expired)
            ->and(clientImportExpiryStatus($stalledImport))->toBe(ClientImportStatus::Expired)
            ->and(clientImportExpiryStatus($moving))->toBe(ClientImportStatus::Analyzing)
            ->and(clientImportExpiryRowCount($moving))->toBe(1)
            ->and(clientImportExpiryStatus($idle))->toBe(ClientImportStatus::Analyzed)
            ->and(clientImportExpiryRowCount($idle))->toBe(1);
    });

    it('não expira o pedido parado cujo progresso chega entre a seleção dos vencidos e a trava', function (): void {
        $import = clientImportExpiryWithFiles($this->admin, ClientImportStatus::Analyzing, 31);
        $armed = true;

        DB::connection()->beforeExecuting(function (string $query) use (&$armed, $import): void {
            if (! $armed || ! str_contains($query, 'from "client_imports"') || ! str_contains($query, 'for update')) {
                return;
            }

            $armed = false;
            DB::table('client_imports')->where('id', $import->id)->update(['updated_at' => now(), 'processed_rows' => 1]);
        });

        $this->artisan('clients:expire-imports')
            ->expectsOutputToContain('0 importação')
            ->assertSuccessful();

        expect($armed)->toBeFalse()
            ->and(clientImportExpiryStatus($import))->toBe(ClientImportStatus::Analyzing)
            ->and(clientImportExpiryRowCount($import))->toBe(1);
        Storage::disk(config('clinical.disk'))->assertExists(clientImportExpirySource($import));
    });

    it('expira o pedido mesmo com o disco recusando apagar os arquivos, deixa os caminhos pendentes e termina com falha', function (): void {
        $import = clientImportExpiryWithFiles($this->admin, ClientImportStatus::Analyzed, 24 * 60 + 1);
        clientImportExpiryDiskRefusingDelete();

        $this->artisan('clients:expire-imports')
            ->expectsOutputToContain('1 importação')
            ->assertFailed();

        expect(clientImportExpiryStatus($import))->toBe(ClientImportStatus::Expired)
            ->and(clientImportExpiryRowCount($import))->toBe(0)
            ->and(PendingFileDeletion::query()->orderBy('path')->pluck('path')->all())
            ->toBe([clientImportExpiryReport($import), clientImportExpirySource($import)]);
    });
});

describe('trilha da expiração', function (): void {
    it('grava client_import.expired com as contagens parciais, em nome de quem pediu e sem dado pessoal, ao expirar o pedido que já importou parte', function (ClientImportStatus $status, int $createdMinutesAgo): void {
        $import = clientImportExpiryWithFiles($this->admin, $status, $createdMinutesAgo, ['total_rows' => 7]);
        clientImportExpiryWithOutcomes(
            $import,
            ClientImportRowStatus::Imported, ClientImportRowStatus::Imported, ClientImportRowStatus::Imported,
            ClientImportRowStatus::Duplicated, ClientImportRowStatus::Rejected, ClientImportRowStatus::Valid,
        );

        $this->artisan('clients:expire-imports')->assertSuccessful();

        $audit = clientImportExpiryAudits()->sole();

        expect(clientImportExpiryStatus($import))->toBe(ClientImportStatus::Expired)
            ->and($audit->log_name)->toBe('client-imports')
            ->and($audit->properties->toArray())->toBe([
                'import_id' => $import->id, 'rows' => 7, 'imported' => 3, 'duplicated' => 1, 'rejected' => 1,
            ])
            ->and($audit->causer_type)->toBe((new User)->getMorphClass())
            ->and($audit->causer_id)->toBe($this->admin->id)
            ->and($audit->subject_id)->toBe($this->clinic->id);
    })->with([
        'em importação, parado' => [ClientImportStatus::Importing, 31],
        'com falha na importação, vencido' => [ClientImportStatus::ImportFailed, 24 * 60 + 1],
    ]);

    it('expira sem gravar na trilha o pedido que não chegou a importar', function (ClientImportStatus $status, int $createdMinutesAgo): void {
        $import = clientImportExpiryWithFiles($this->admin, $status, $createdMinutesAgo);

        $this->artisan('clients:expire-imports')->assertSuccessful();

        expect(clientImportExpiryStatus($import))->toBe(ClientImportStatus::Expired)
            ->and(clientImportExpiryAudits())->toBeEmpty();
    })->with([
        'em análise, parado' => [ClientImportStatus::Analyzing, 31],
        'analisado, vencido' => [ClientImportStatus::Analyzed, 24 * 60 + 1],
    ]);

    it('não grava na trilha o pedido em importação cujo progresso chega entre a seleção dos vencidos e a trava', function (): void {
        $import = clientImportExpiryWithFiles($this->admin, ClientImportStatus::Importing, 31, ['total_rows' => 2]);
        clientImportExpiryWithOutcomes($import, ClientImportRowStatus::Imported);
        $armed = true;

        DB::connection()->beforeExecuting(function (string $query) use (&$armed, $import): void {
            if (! $armed || ! str_contains($query, 'from "client_imports"') || ! str_contains($query, 'for update')) {
                return;
            }

            $armed = false;
            DB::table('client_imports')->where('id', $import->id)->update(['updated_at' => now(), 'processed_rows' => 1]);
        });

        $this->artisan('clients:expire-imports')->assertSuccessful();

        expect($armed)->toBeFalse()
            ->and(clientImportExpiryStatus($import))->toBe(ClientImportStatus::Importing)
            ->and(clientImportExpiryAudits())->toBeEmpty();
    });
});

describe('lote que chega depois da expiração', function (): void {
    it('não grava linha nem paciente e não tira o pedido de expirado', function (Closure $pending, string $jobClass): void {
        Queue::fake();
        $id = clientImportExpiryRequest($this->admin, [ClientImportCsv::row(1), ClientImportCsv::row(2, ['cpf' => '123'])]);
        $pending->call($this, $id);
        $import = ClientImport::query()->withoutGlobalScope('tenant')->findOrFail($id);

        $this->travel(25)->hours();
        $this->app['auth']->forgetGuards();
        $this->artisan('clients:expire-imports')->assertSuccessful();

        expect(ClientImportWorker::drain($jobClass))->toBeGreaterThan(0)
            ->and(clientImportExpiryStatus($import))->toBe(ClientImportStatus::Expired)
            ->and(clientImportExpiryRowCount($import))->toBe(0)
            ->and(User::query()->withoutGlobalScopes()->where('cpf', ClientImportCsv::cpf(1))->exists())->toBeFalse();
        Storage::disk(config('clinical.disk'))->assertMissing([clientImportExpirySource($import), clientImportExpiryReport($import)]);
    })->with([
        'lote da análise' => [fn (string $id): null => null, AnalyzeClientImportChunk::class],
        'lote da importação' => [function (string $id): void {
            ClientImportWorker::drain(AnalyzeClientImportChunk::class);
            Passport::actingAs($this->admin);
            $this->postJson(CLIENT_IMPORT_EXPIRY_URL."/{$id}/confirm")->assertStatus(202);
        }, ImportClientsChunk::class],
    ]);

    it('apaga o relatório gravado pelo último lote quando o pedido expira antes do desfecho, sem registrar a conclusão', function (): void {
        Queue::fake();
        $id = clientImportExpiryRequest($this->admin, [ClientImportCsv::row(1), ClientImportCsv::row(2, ['cpf' => '123'])]);
        ClientImportWorker::drain(AnalyzeClientImportChunk::class);
        Passport::actingAs($this->admin);
        $this->postJson(CLIENT_IMPORT_EXPIRY_URL."/{$id}/confirm")->assertStatus(202);
        $import = ClientImport::query()->withoutGlobalScope('tenant')->findOrFail($id);
        clientImportExpiryDiskBeforeReportPut(function (): void {
            $this->travel(25)->hours();
            Artisan::call('clients:expire-imports');
        });

        ClientImportWorker::drain(ImportClientsChunk::class);

        expect(clientImportExpiryStatus($import))->toBe(ClientImportStatus::Expired)
            ->and(Activity::query()->where('description', 'client_import.completed')->exists())->toBeFalse();
        Storage::disk(config('clinical.disk'))->assertMissing([clientImportExpirySource($import), clientImportExpiryReport($import)]);
    });

    it('apaga o relatório gravado pelo último lote quando a clínica é expurgada antes do desfecho, sem registrar a conclusão e sem lançar', function (): void {
        Queue::fake();
        $id = clientImportExpiryRequest($this->admin, [ClientImportCsv::row(1), ClientImportCsv::row(2, ['cpf' => '123'])]);
        ClientImportWorker::drain(AnalyzeClientImportChunk::class);
        Passport::actingAs($this->admin);
        $this->postJson(CLIENT_IMPORT_EXPIRY_URL."/{$id}/confirm")->assertStatus(202);
        $import = ClientImport::query()->withoutGlobalScope('tenant')->findOrFail($id);
        $purged = false;
        clientImportExpiryDiskBeforeReportPut(function () use (&$purged): void {
            app(ClinicPurgeRepositoryInterface::class)->purge($this->clinic->id);
            $purged = true;
        });

        expect(ClientImportWorker::drain(ImportClientsChunk::class))->toBeGreaterThan(0)
            ->and($purged)->toBeTrue()
            ->and(ClientImport::query()->withoutGlobalScope('tenant')->whereKey($id)->exists())->toBeFalse()
            ->and(Activity::query()->where('description', 'client_import.completed')->exists())->toBeFalse();
        Storage::disk(config('clinical.disk'))->assertMissing(clientImportExpiryReport($import));
    });
});

describe('pedido vencido na API', function (): void {
    it('mostra o pedido como expirado, recusa linhas, nova análise e confirmação com 409 e some do mais recente', function (array $attributes): void {
        Queue::fake();
        $import = clientImportExpiryWithFiles($this->admin, ClientImportStatus::Analyzed, 60, $attributes);
        Passport::actingAs($this->admin);

        $this->getJson(CLIENT_IMPORT_EXPIRY_URL."/{$import->id}")->assertOk()->assertJsonPath('data.status', 'expired');

        foreach ([['GET', '/rows'], ['POST', '/preview'], ['POST', '/confirm']] as [$method, $suffix]) {
            $this->json($method, CLIENT_IMPORT_EXPIRY_URL."/{$import->id}{$suffix}")
                ->assertConflict()
                ->assertJsonPath('code', 'RESOURCE_CONFLICT')
                ->assertJsonPath('message', CLIENT_IMPORT_EXPIRY_MESSAGE)
                ->assertJsonMissingPath('data');
        }

        $this->getJson(CLIENT_IMPORT_EXPIRY_URL.'/latest')->assertOk()->assertExactJson(['data' => null]);
        Queue::assertNothingPushed();
    })->with([
        'vencido pelo prazo, antes da rotina' => [['expires_at' => CarbonImmutable::parse(CLIENT_IMPORT_EXPIRY_NOW, 'UTC')->subMinute()]],
        'expirado pela rotina antes do prazo' => [['status' => ClientImportStatus::Expired]],
    ]);
});

describe('lote que chega depois do prazo, antes da rotina', function (): void {
    it('não grava paciente nem conclui a importação, deixa o pedido em importação até a rotina expirá-lo e gravar as parciais na trilha', function (): void {
        Queue::fake();
        $id = clientImportExpiryRequest($this->admin, [ClientImportCsv::row(1), ClientImportCsv::row(2, ['cpf' => '123'])]);
        ClientImportWorker::drain(AnalyzeClientImportChunk::class);
        Passport::actingAs($this->admin);
        $this->postJson(CLIENT_IMPORT_EXPIRY_URL."/{$id}/confirm")->assertStatus(202);
        $import = ClientImport::query()->withoutGlobalScope('tenant')->findOrFail($id);
        $this->travelTo(CarbonImmutable::instance($import->expires_at)->addMinute());

        expect(ClientImportWorker::drain(ImportClientsChunk::class))->toBeGreaterThan(0)
            ->and(clientImportExpiryStatus($import))->toBe(ClientImportStatus::Importing)
            ->and(User::query()->withoutGlobalScopes()->where('cpf', ClientImportCsv::cpf(1))->exists())->toBeFalse()
            ->and(Activity::query()->where('description', 'client_import.completed')->exists())->toBeFalse();

        $this->artisan('clients:expire-imports')->assertSuccessful();

        expect(clientImportExpiryStatus($import))->toBe(ClientImportStatus::Expired)
            ->and(clientImportExpiryAudits()->sole()->properties->toArray())->toBe([
                'import_id' => $id, 'rows' => 2, 'imported' => 0, 'duplicated' => 0, 'rejected' => 1,
            ]);
    });

    it('não grava linha da análise, deixa o pedido em análise e a rotina o expira sem gravar na trilha', function (): void {
        Queue::fake();
        $id = clientImportExpiryRequest($this->admin, [ClientImportCsv::row(1), ClientImportCsv::row(2)]);
        $import = ClientImport::query()->withoutGlobalScope('tenant')->findOrFail($id);
        $this->travelTo(CarbonImmutable::instance($import->expires_at)->addMinute());

        expect(ClientImportWorker::drain(AnalyzeClientImportChunk::class))->toBeGreaterThan(0)
            ->and(clientImportExpiryStatus($import))->toBe(ClientImportStatus::Analyzing)
            ->and(clientImportExpiryRowCount($import))->toBe(0);

        $this->artisan('clients:expire-imports')->assertSuccessful();

        expect(clientImportExpiryStatus($import))->toBe(ClientImportStatus::Expired)
            ->and(clientImportExpiryAudits())->toBeEmpty();
    });

    it('não grava nada quando o prazo vence entre a leitura do pedido e a trava, e a API mostra o pedido expirado sem relatório', function (Closure $armDeadline): void {
        Queue::fake();
        $id = clientImportExpiryRequest($this->admin, [ClientImportCsv::row(1), ClientImportCsv::row(2, ['cpf' => '123'])]);
        ClientImportWorker::drain(AnalyzeClientImportChunk::class);
        Passport::actingAs($this->admin);
        $this->postJson(CLIENT_IMPORT_EXPIRY_URL."/{$id}/confirm")->assertStatus(202);
        $import = ClientImport::query()->withoutGlobalScope('tenant')->findOrFail($id);
        $this->travelTo(CarbonImmutable::instance($import->expires_at)->subSecond());
        $fired = $armDeadline->call($this, CarbonImmutable::instance($import->expires_at)->addMinute());
        $patientsBefore = User::query()->withoutGlobalScopes()->where('cpf', ClientImportCsv::cpf(1))->count();
        $resultBefore = $import->fresh()->result;

        ClientImportWorker::drain(ImportClientsChunk::class);

        expect($fired())->toBeTrue()
            ->and(clientImportExpiryStatus($import))->toBe(ClientImportStatus::Importing)
            ->and(ClientImport::query()->withoutGlobalScope('tenant')->findOrFail($id)->result)->toBe($resultBefore)
            ->and(User::query()->withoutGlobalScopes()->where('cpf', ClientImportCsv::cpf(1))->count())->toBe($patientsBefore)
            ->and(Activity::query()->where('description', 'client_import.completed')->exists())->toBeFalse();

        Passport::actingAs($this->admin);
        $this->getJson(CLIENT_IMPORT_EXPIRY_URL."/{$id}")
            ->assertOk()
            ->assertJsonPath('data.status', 'expired')
            ->assertJsonPath('data.report_url', null);
    })->with([
        'no lote' => [function (CarbonImmutable $late): Closure {
            $armed = true;

            DB::connection()->beforeExecuting(function (string $query) use (&$armed, $late): void {
                if (! $armed || ! str_contains($query, 'from "client_imports"') || ! str_contains($query, 'for update')) {
                    return;
                }

                $armed = false;
                $this->travelTo($late);
            });

            return function () use (&$armed): bool {
                return ! $armed;
            };
        }],
        'no desfecho' => [function (CarbonImmutable $late): Closure {
            ClientImportWorker::run(ClientImportWorker::nextPending(ImportClientsChunk::class));
            $fired = false;
            clientImportExpiryDiskBeforeReportPut(function () use (&$fired, $late): void {
                $fired = true;
                $this->travelTo($late);
            });

            return function () use (&$fired): bool {
                return $fired;
            };
        }],
    ]);

    it('trata o pedido como vencido no instante exato do prazo, na consulta, no mais recente e no lote', function (): void {
        Queue::fake();
        $id = clientImportExpiryRequest($this->admin, [ClientImportCsv::row(1)]);
        $import = ClientImport::query()->withoutGlobalScope('tenant')->findOrFail($id);
        $this->travelTo(CarbonImmutable::instance($import->expires_at));
        Passport::actingAs($this->admin);

        $this->getJson(CLIENT_IMPORT_EXPIRY_URL."/{$id}")->assertOk()->assertJsonPath('data.status', 'expired');
        $this->getJson(CLIENT_IMPORT_EXPIRY_URL.'/latest')->assertOk()->assertExactJson(['data' => null]);

        expect(ClientImportWorker::drain(AnalyzeClientImportChunk::class))->toBeGreaterThan(0)
            ->and(clientImportExpiryRowCount($import))->toBe(0);
    });
});
