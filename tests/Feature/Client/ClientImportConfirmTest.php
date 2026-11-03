<?php

declare(strict_types=1);

use App\Jobs\ImportClientsChunk;
use App\Models\ClientImport;
use App\Models\ClientImportRow;
use App\Models\Clinic;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Laravel\Passport\Passport;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\ClientImportCsv;
use Tests\Support\ClientImportWorker;

uses(RefreshDatabase::class);

const CLIENT_IMPORT_CONFIRM_NOW = '2026-11-03 15:00:00';

const CLIENT_IMPORT_CONFIRM_URL = '/api/v1/clients/imports';

const CLIENT_IMPORT_CONFIRM_MASKED_PHONE = '(48) 99999-8888';

const CLIENT_IMPORT_CONFIRM_EMAIL_IN_USE = 'E-mail: e-mail não importado: endereço já em uso';

/**
 * @param  list<list<string>>  $rows
 */
function clientImportConfirmAnalyzed(User $actor, array $rows): ClientImport
{
    Passport::actingAs($actor);

    $id = test()->post(CLIENT_IMPORT_CONFIRM_URL, ['file' => ClientImportCsv::upload($rows)], ['Accept' => 'application/json'])
        ->assertStatus(202)
        ->json('data.id');

    $import = ClientImport::query()->withoutGlobalScope('tenant')->findOrFail($id);

    expect($import->status->value)->toBe('analyzed');

    return $import;
}

/**
 * @return list<list<string>>
 */
function clientImportConfirmSeeds(int $count): array
{
    return array_map(static fn (int $seed): array => ClientImportCsv::row($seed), range(1, $count));
}

function clientImportConfirm(User $actor, ClientImport $import): array
{
    Passport::actingAs($actor);

    return test()->postJson(CLIENT_IMPORT_CONFIRM_URL."/{$import->id}/confirm")->assertStatus(202)->json('data');
}

function clientImportConfirmShown(User $actor, ClientImport $import): array
{
    Passport::actingAs($actor);

    return test()->getJson(CLIENT_IMPORT_CONFIRM_URL."/{$import->id}")->assertOk()->json('data');
}

function clientImportConfirmRow(ClientImport $import, int $line): ClientImportRow
{
    return ClientImportRow::query()->withoutGlobalScope('tenant')
        ->where('client_import_id', $import->id)
        ->where('line', $line)
        ->sole();
}

function clientImportConfirmPatientsWithCpf(string $cpf): int
{
    return User::query()->withoutGlobalScopes()->withTrashed()->where('cpf', $cpf)->count();
}

function clientImportConfirmPatientOf(Clinic $clinic, string $cpf): User
{
    return User::query()->withoutGlobalScopes()->where('clinic_id', $clinic->id)->where('cpf', $cpf)->sole();
}

function clientImportConfirmExisting(Clinic $clinic, string $cpf, array $attributes = []): User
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

/**
 * @return list<string>
 */
function clientImportConfirmCpfs(int $count): array
{
    return array_map(static fn (int $seed): string => ClientImportCsv::cpf($seed), range(1, $count));
}

function clientImportConfirmFailUserInsertAfter(int $successful, bool &$armed): void
{
    $inserted = 0;

    DB::connection()->beforeExecuting(function (string $query) use (&$inserted, &$armed, $successful): void {
        if (! $armed || ! str_starts_with($query, 'insert into "users"')) {
            return;
        }

        if (++$inserted > $successful) {
            throw new RuntimeException('worker morto no meio do lote');
        }
    });
}

function clientImportConfirmCreationCauser(User $subject): ?string
{
    return Activity::query()->where('subject_type', User::class)->where('subject_id', $subject->id)->where('description', 'created')->sole()->causer_id;
}

/**
 * @return list<list<string>>
 */
function clientImportConfirmReport(string $content): array
{
    expect($content)->toStartWith("\u{FEFF}");

    $lines = array_values(array_filter(explode("\r\n", substr($content, 3)), static fn (string $line): bool => $line !== ''));

    return array_map(static fn (string $line): array => str_getcsv($line, ';', '"', ''), $lines);
}

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse(CLIENT_IMPORT_CONFIRM_NOW, 'UTC'));

    Storage::fake(config('clinical.disk'));

    $this->clinic = Clinic::factory()->create();
    $this->otherClinic = Clinic::factory()->create();
    $this->owner = ClientImportCsv::member($this->clinic, 'owner');
    $this->admin = ClientImportCsv::member($this->clinic, 'admin');
});

describe('POST /api/v1/clients/imports/{id}/confirm', function (): void {
    it('responde 202 com o pedido em importação e agenda o primeiro lote', function (): void {
        $import = clientImportConfirmAnalyzed($this->admin, [ClientImportCsv::row(1)]);
        Queue::fake();

        $data = clientImportConfirm($this->admin, $import);

        expect($data['id'])->toBe($import->id)
            ->and($data['status'])->toBe('importing')
            ->and($data['report_url'])->toBeNull()
            ->and($import->fresh()->status->value)->toBe('importing')
            ->and(clientImportConfirmPatientsWithCpf(ClientImportCsv::cpf(1)))->toBe(0);

        Queue::assertPushed(ImportClientsChunk::class, fn (ImportClientsChunk $job): bool => $job->clientImportId === $import->id && $job->clinicId === $this->clinic->id);
        Queue::assertPushed(ImportClientsChunk::class, 1);
    });

    it('responde 409 RESOURCE_CONFLICT fora da prévia pronta ou da importação falha e com outro pedido ativo, sem agendar lote', function (Closure $scenario): void {
        Queue::fake();
        $import = $scenario->call($this);
        $before = $import->fresh()->status;
        Passport::actingAs($this->admin);

        $this->postJson(CLIENT_IMPORT_CONFIRM_URL."/{$import->id}/confirm")
            ->assertConflict()
            ->assertJsonPath('code', 'RESOURCE_CONFLICT');

        expect($import->fresh()->status)->toBe($before);

        Queue::assertNothingPushed();
    })->with([
        'em análise' => [fn (): ClientImport => ClientImport::factory()->analyzing()->create(['clinic_id' => $this->clinic->id, 'requested_by' => $this->admin->id])],
        'análise falha' => [fn (): ClientImport => ClientImport::factory()->create(['clinic_id' => $this->clinic->id, 'requested_by' => $this->admin->id, 'status' => 'analysis_failed'])],
        'confirmada de novo durante a importação' => [fn (): ClientImport => ClientImport::factory()->create(['clinic_id' => $this->clinic->id, 'requested_by' => $this->admin->id, 'status' => 'importing'])],
        'importação concluída' => [fn (): ClientImport => ClientImport::factory()->create(['clinic_id' => $this->clinic->id, 'requested_by' => $this->admin->id, 'status' => 'completed'])],
        'pedido vencido' => [fn (): ClientImport => ClientImport::factory()->create(['clinic_id' => $this->clinic->id, 'requested_by' => $this->admin->id, 'expires_at' => now()->subMinute()])],
        'colega com pedido em análise' => [function (): ClientImport {
            ClientImport::factory()->analyzing()->create(['clinic_id' => $this->clinic->id, 'requested_by' => $this->owner->id]);

            return ClientImport::factory()->create(['clinic_id' => $this->clinic->id, 'requested_by' => $this->admin->id]);
        }],
    ]);

    it('recusa a 11ª confirmação do mesmo usuário no minuto com 429 TOO_MANY_REQUESTS', function (): void {
        Queue::fake();
        $import = ClientImport::factory()->create(['clinic_id' => $this->clinic->id, 'requested_by' => $this->admin->id]);
        Passport::actingAs($this->admin);

        foreach (range(1, 10) as $_) {
            ClientImport::query()->whereKey($import->id)->update(['status' => 'analyzed']);

            $this->postJson(CLIENT_IMPORT_CONFIRM_URL."/{$import->id}/confirm")->assertStatus(202);
        }

        ClientImport::query()->whereKey($import->id)->update(['status' => 'analyzed']);

        $this->postJson(CLIENT_IMPORT_CONFIRM_URL."/{$import->id}/confirm")
            ->assertTooManyRequests()
            ->assertJsonPath('code', 'TOO_MANY_REQUESTS');

        Queue::assertPushed(ImportClientsChunk::class, 10);
    });
});

describe('importação concluída', function (): void {
    it('grava as válidas na clínica do pedido com papel de paciente e telefone normalizado, sem avisar ninguém, e fecha com resultado, relatório, auditoria só de contagens e arquivo apagado', function (): void {
        Notification::fake();
        Mail::fake();
        clientImportConfirmExisting($this->clinic, ClientImportCsv::cpf(5));

        $import = clientImportConfirmAnalyzed($this->admin, [
            ClientImportCsv::row(1, ['phone' => '5548999998888', 'email' => 'maria@exemplo.com']),
            ClientImportCsv::row(2, ['phone' => '+55 (48) 99999-8888']),
            ClientImportCsv::row(3, ['phone' => '48 99999 8888', 'birth_date' => '10/01/2015', 'guardian_name' => 'Joana Mãe', 'guardian_cpf' => '529.982.247-25']),
            ClientImportCsv::row(4, ['cpf' => '123.456']),
            ClientImportCsv::row(5),
            ClientImportCsv::row(6, ['cpf' => '111', 'phone' => '1,23E+10']),
        ]);
        $rejectedMotive = implode('; ', array_column(clientImportConfirmRow($import, 7)->errors, 'message'));

        clientImportConfirm($this->admin, $import);
        $shown = clientImportConfirmShown($this->admin, $import);

        expect($shown['status'])->toBe('completed')
            ->and($shown['result'])->toBe(['imported' => 3, 'duplicated' => 1, 'rejected' => 2])
            ->and($shown['report_url'])->toBeString()
            ->and($rejectedMotive)->toMatch('/^CPF: .+; Telefone: .+$/');

        app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);

        foreach ([1, 2, 3] as $seed) {
            $patient = clientImportConfirmPatientOf($this->clinic, ClientImportCsv::cpf($seed));

            expect($patient->phone)->toBe(CLIENT_IMPORT_CONFIRM_MASKED_PHONE)
                ->and($patient->hasRole('client'))->toBeTrue()
                ->and($patient->name)->toBe("Paciente {$seed}");
        }

        expect(clientImportConfirmPatientOf($this->clinic, ClientImportCsv::cpf(1))->email)->toBe('maria@exemplo.com')
            ->and(clientImportConfirmPatientOf($this->clinic, ClientImportCsv::cpf(3))->guardian_cpf)->toBe('52998224725')
            ->and(clientImportConfirmPatientsWithCpf(ClientImportCsv::cpf(5)))->toBe(1);

        $disk = Storage::disk(config('clinical.disk'));
        $disk->assertMissing("clinics/{$this->clinic->id}/imports/clients/{$import->id}/source.csv");

        $audit = Activity::query()->where('log_name', 'client-imports')->where('description', 'client_import.completed')->sole();

        expect($audit->properties->toArray())->toBe([
            'import_id' => $import->id, 'rows' => 6, 'imported' => 3, 'duplicated' => 1, 'rejected' => 2,
        ]);

        Notification::assertNothingSent();
        Mail::assertNothingOutgoing();

        $this->app['auth']->forgetGuards();
        $download = $this->get($shown['report_url'])->assertOk();

        expect($download->headers->get('Content-Type'))->toBe('text/csv; charset=utf-8')
            ->and($download->headers->get('Content-Disposition'))->toBe('attachment; filename=pacientes-recusados-2026-11-03.csv')
            ->and(clientImportConfirmReport($download->streamedContent()))->toBe([
                [...ClientImportCsv::HEADER, 'Motivo'],
                [...ClientImportCsv::row(4, ['cpf' => '123.456']), clientImportConfirmRow($import, 5)->errors[0]['message']],
                [...ClientImportCsv::row(6, ['cpf' => '111', 'phone' => '1,23E+10']), $rejectedMotive],
            ]);

        $this->travelTo(CarbonImmutable::parse(CLIENT_IMPORT_CONFIRM_NOW, 'UTC')->addMinutes(16));

        expect($this->get($shown['report_url'])->status())->toBe(403);
    });

    it('responde 404 NOT_FOUND na URL assinada do relatório de pedido inexistente e de pedido concluído sem relatório', function (Closure $importId): void {
        $url = URL::temporarySignedRoute('clinical.imports.report', now()->addMinutes(15), ['import' => $importId->call($this)]);
        $this->app['auth']->forgetGuards();

        $this->getJson($url)->assertNotFound()->assertJsonPath('code', 'NOT_FOUND');
    })->with([
        'pedido inexistente' => [fn (): string => (string) Str::uuid()],
        'pedido concluído sem linha recusada' => [function (): string {
            $import = clientImportConfirmAnalyzed($this->admin, [ClientImportCsv::row(1)]);
            clientImportConfirm($this->admin, $import);

            return $import->id;
        }],
    ]);

    it('a ficha importada abre e salva no PUT do cadastro sem nenhuma mudança', function (): void {
        $import = clientImportConfirmAnalyzed($this->admin, [
            ClientImportCsv::row(1, ['phone' => '5548999998888', 'birth_date' => '10/01/2015', 'guardian_name' => 'Joana Mãe', 'guardian_cpf' => '529.982.247-25', 'notes' => 'Alergia a dipirona']),
        ]);
        clientImportConfirm($this->admin, $import);
        $patient = clientImportConfirmPatientOf($this->clinic, ClientImportCsv::cpf(1));

        $record = $this->getJson("/api/v1/clients/{$patient->id}")->assertOk()->json('data');
        $fields = array_intersect_key($record, array_flip(['full_name', 'cpf', 'birth_date', 'phone', 'email', 'gender', 'notes', 'guardian_name', 'guardian_cpf']));

        $saved = $this->putJson("/api/v1/clients/{$patient->id}", $fields)->assertOk()->json('data');

        expect(array_intersect_key($saved, $fields))->toBe($fields);
    });

    it('não oferece relatório quando nenhuma linha foi recusada', function (): void {
        $import = clientImportConfirmAnalyzed($this->admin, [ClientImportCsv::row(1)]);

        clientImportConfirm($this->admin, $import);
        $shown = clientImportConfirmShown($this->admin, $import);

        expect($shown['status'])->toBe('completed')
            ->and($shown['result'])->toBe(['imported' => 1, 'duplicated' => 0, 'rejected' => 0])
            ->and($shown['report_url'])->toBeNull();

        Storage::disk(config('clinical.disk'))->assertMissing("clinics/{$this->clinic->id}/imports/clients/{$import->id}/report.csv");
    });

    it('importa um arquivo de algumas centenas de linhas em lotes de 100 encadeados até concluir', function (): void {
        $import = clientImportConfirmAnalyzed($this->admin, clientImportConfirmSeeds(250));
        Queue::fake();
        clientImportConfirm($this->admin, $import);

        ClientImportWorker::run(ClientImportWorker::nextPending(ImportClientsChunk::class));
        $afterFirst = $import->fresh();

        ClientImportWorker::drain(ImportClientsChunk::class);
        $shown = clientImportConfirmShown($this->admin, $import);

        expect($afterFirst->status->value)->toBe('importing')
            ->and($afterFirst->result)->toBe(['imported' => 100, 'duplicated' => 0, 'rejected' => 0])
            ->and($shown['status'])->toBe('completed')
            ->and($shown['progress'])->toBe(['processed' => 250, 'total' => 250])
            ->and($shown['result'])->toBe(['imported' => 250, 'duplicated' => 0, 'rejected' => 0])
            ->and(User::query()->withoutGlobalScopes()->where('clinic_id', $this->clinic->id)->whereIn('cpf', clientImportConfirmCpfs(250))->count())->toBe(250);
    });
});

describe('corrida entre a prévia e a confirmação', function (): void {
    it('marca como Já cadastrado o CPF cadastrado depois da prévia, sem erro nem paciente em dobro', function (): void {
        $import = clientImportConfirmAnalyzed($this->admin, [ClientImportCsv::row(1), ClientImportCsv::row(2)]);
        clientImportConfirmExisting($this->clinic, ClientImportCsv::cpf(2));

        clientImportConfirm($this->admin, $import);

        expect(clientImportConfirmShown($this->admin, $import)['result'])->toBe(['imported' => 1, 'duplicated' => 1, 'rejected' => 0])
            ->and(clientImportConfirmRow($import, 3)->status->value)->toBe('duplicated')
            ->and(clientImportConfirmRow($import, 3)->errors)->toBe([['column' => null, 'header' => null, 'field' => null, 'value' => null, 'message' => 'Já cadastrado']])
            ->and(clientImportConfirmPatientsWithCpf(ClientImportCsv::cpf(2)))->toBe(1);
    });

    it('grava sem e-mail e avisa na coluna E-mail a paciente cujo e-mail passou a ser usado depois da prévia', function (): void {
        $import = clientImportConfirmAnalyzed($this->admin, [ClientImportCsv::row(1, ['email' => 'maria@exemplo.com'])]);
        clientImportConfirmExisting($this->otherClinic, ClientImportCsv::cpf(900), ['email' => 'maria@exemplo.com']);

        clientImportConfirm($this->admin, $import);
        $row = clientImportConfirmRow($import, 2);

        expect($row->status->value)->toBe('imported')
            ->and(clientImportConfirmPatientOf($this->clinic, ClientImportCsv::cpf(1))->email)->toBeNull()
            ->and($row->warnings)->toHaveCount(1)
            ->and($row->warnings[0])->toMatchArray(['column' => 4, 'header' => 'E-mail', 'field' => 'email', 'value' => 'maria@exemplo.com', 'message' => CLIENT_IMPORT_CONFIRM_EMAIL_IN_USE]);
    });
});

describe('falha e retomada', function (): void {
    it('preserva os lotes já gravados quando um lote cai no meio, leva o pedido a import_failed com o parcial e a retomada completa sem duplicar', function (): void {
        $import = clientImportConfirmAnalyzed($this->admin, clientImportConfirmSeeds(150));
        Queue::fake();
        clientImportConfirm($this->admin, $import);

        ClientImportWorker::run(ClientImportWorker::nextPending(ImportClientsChunk::class));

        $armed = true;
        clientImportConfirmFailUserInsertAfter(30, $armed);
        $broken = ClientImportWorker::nextPending(ImportClientsChunk::class);

        expect(fn () => ClientImportWorker::run($broken))->toThrow(RuntimeException::class, 'worker morto no meio do lote');

        $broken->failed(new RuntimeException('tentativas esgotadas'));
        $armed = false;
        $failed = clientImportConfirmShown($this->admin, $import);

        expect($failed['status'])->toBe('import_failed')
            ->and($failed['result'])->toBe(['imported' => 100, 'duplicated' => 0, 'rejected' => 0])
            ->and(User::query()->withoutGlobalScopes()->where('clinic_id', $this->clinic->id)->whereIn('cpf', clientImportConfirmCpfs(150))->count())->toBe(100);

        clientImportConfirm($this->admin, $import);
        ClientImportWorker::drain(ImportClientsChunk::class);
        $resumed = clientImportConfirmShown($this->admin, $import);

        expect($resumed['status'])->toBe('completed')
            ->and($resumed['result'])->toBe(['imported' => 150, 'duplicated' => 0, 'rejected' => 0])
            ->and(User::query()->withoutGlobalScopes()->where('clinic_id', $this->clinic->id)->whereIn('cpf', clientImportConfirmCpfs(150))->count())->toBe(150);
    });

    it('lote e falha de uma importação anterior à retomada não gravam paciente nem derrubam a retomada', function (): void {
        $import = clientImportConfirmAnalyzed($this->admin, [ClientImportCsv::row(1), ClientImportCsv::row(2)]);
        Queue::fake();
        clientImportConfirm($this->admin, $import);
        $stale = ClientImportWorker::nextPending(ImportClientsChunk::class);
        $stale->failed(new RuntimeException('tentativas esgotadas'));

        clientImportConfirm($this->admin, $import);
        $current = ClientImportWorker::nextPending(ImportClientsChunk::class);

        ClientImportWorker::run($stale);
        $stale->failed(new RuntimeException('tentativas esgotadas'));

        expect($import->fresh()->status->value)->toBe('importing')
            ->and(clientImportConfirmPatientsWithCpf(ClientImportCsv::cpf(1)))->toBe(0)
            ->and(clientImportConfirmRow($import, 2)->status->value)->toBe('valid');

        ClientImportWorker::run($current);
        ClientImportWorker::drain(ImportClientsChunk::class);

        expect($import->fresh()->status->value)->toBe('completed')
            ->and($import->fresh()->result)->toBe(['imported' => 2, 'duplicated' => 0, 'rejected' => 0]);
    });

    it('lote repetido depois da importação concluída não grava paciente nem registra outra conclusão', function (): void {
        $import = clientImportConfirmAnalyzed($this->admin, [ClientImportCsv::row(1)]);
        Queue::fake();
        clientImportConfirm($this->admin, $import);
        ClientImportWorker::drain(ImportClientsChunk::class);

        foreach (Queue::pushed(ImportClientsChunk::class) as $job) {
            app()->call([$job, 'handle']);
        }

        expect($import->fresh()->status->value)->toBe('completed')
            ->and(clientImportConfirmPatientsWithCpf(ClientImportCsv::cpf(1)))->toBe(1)
            ->and(Activity::query()->where('description', 'client_import.completed')->count())->toBe(1);
    });
});

describe('isolamento no worker', function (): void {
    it('sem usuário autenticado, grava os pacientes na clínica do pedido, ignora CPF igual de outra clínica e devolve o time do registrador de permissões como estava', function (): void {
        $import = clientImportConfirmAnalyzed($this->admin, [ClientImportCsv::row(1), ClientImportCsv::row(2)]);
        Queue::fake();
        clientImportConfirm($this->admin, $import);
        clientImportConfirmExisting($this->otherClinic, ClientImportCsv::cpf(1));
        app(PermissionRegistrar::class)->setPermissionsTeamId(null);

        ClientImportWorker::run(ClientImportWorker::nextPending(ImportClientsChunk::class));

        expect(app(PermissionRegistrar::class)->getPermissionsTeamId())->toBeNull()
            ->and(clientImportConfirmPatientOf($this->clinic, ClientImportCsv::cpf(1))->clinic_id)->toBe($this->clinic->id)
            ->and(clientImportConfirmPatientOf($this->clinic, ClientImportCsv::cpf(2))->clinic_id)->toBe($this->clinic->id)
            ->and($import->fresh()->result)->toBe(['imported' => 2, 'duplicated' => 0, 'rejected' => 0]);
    });

    it('não toca o pedido quando o lote chega com o id de outra clínica', function (): void {
        $import = clientImportConfirmAnalyzed($this->admin, [ClientImportCsv::row(1)]);
        Queue::fake();
        clientImportConfirm($this->admin, $import);

        ClientImportWorker::run(new ImportClientsChunk($this->otherClinic->id, $import->id, 1));

        expect($import->fresh()->status->value)->toBe('importing')
            ->and(clientImportConfirmPatientsWithCpf(ClientImportCsv::cpf(1)))->toBe(0)
            ->and(clientImportConfirmRow($import, 2)->status->value)->toBe('valid');
    });
});

describe('autoria na trilha de auditoria', function (): void {
    it('registra quem pediu a importação como autor da criação de cada paciente importado e não empresta essa autoria ao que é gravado depois do lote', function (): void {
        $import = clientImportConfirmAnalyzed($this->admin, [ClientImportCsv::row(1), ClientImportCsv::row(2)]);
        Queue::fake();
        clientImportConfirm($this->admin, $import);

        ClientImportWorker::run(ClientImportWorker::nextPending(ImportClientsChunk::class));
        $afterBatch = User::factory()->create(['clinic_id' => $this->clinic->id]);

        expect(clientImportConfirmCreationCauser(clientImportConfirmPatientOf($this->clinic, ClientImportCsv::cpf(1))))->toBe($this->admin->id)
            ->and(clientImportConfirmCreationCauser(clientImportConfirmPatientOf($this->clinic, ClientImportCsv::cpf(2))))->toBe($this->admin->id)
            ->and(clientImportConfirmCreationCauser($afterBatch))->toBeNull();
    });

    it('não empresta a autoria de quem pediu ao que é gravado depois de um lote que cai', function (): void {
        $import = clientImportConfirmAnalyzed($this->admin, [ClientImportCsv::row(1)]);
        Queue::fake();
        clientImportConfirm($this->admin, $import);
        $armed = true;
        clientImportConfirmFailUserInsertAfter(0, $armed);

        expect(fn () => ClientImportWorker::run(ClientImportWorker::nextPending(ImportClientsChunk::class)))
            ->toThrow(RuntimeException::class, 'worker morto no meio do lote');

        $armed = false;
        $afterFailure = User::factory()->create(['clinic_id' => $this->clinic->id]);

        expect(clientImportConfirmCreationCauser($afterFailure))->toBeNull();
    });
});
