<?php

declare(strict_types=1);

use App\Enums\AppointmentStatus;
use App\Enums\ClientExportStatus;
use App\Enums\PermissionName;
use App\Exceptions\ClientExportStorageException;
use App\Jobs\GenerateClientExport;
use App\Models\Appointment;
use App\Models\ClientExport;
use App\Models\Clinic;
use App\Models\Procedure;
use App\Models\User;
use App\Repositories\Contracts\ClientExportAuditRepositoryInterface;
use App\Services\Client\ClientExportService;
use Carbon\CarbonImmutable;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\FailingClientExportCompletionAudit;

uses(RefreshDatabase::class);

const CLIENT_EXPORT_TZ = 'America/Sao_Paulo';

const CLIENT_EXPORT_HEADER = [
    'Nome completo',
    'CPF',
    'Data de nascimento',
    'Telefone',
    'E-mail',
    'Gênero',
    'Responsável',
    'CPF do responsável',
    'VIP',
    'Situação',
    'Cadastrado em',
    'Primeiro atendimento',
    'Último atendimento',
    'Atendimentos concluídos',
];

function clientExportMember(string $clinicId, string $role, array $attributes = []): User
{
    app(PermissionRegistrar::class)->setPermissionsTeamId($clinicId);

    $user = User::factory()->create(['is_active' => true, ...$attributes, 'clinic_id' => $clinicId]);
    $user->assignRole($role);

    return $user;
}

function clientExportVisit(User $client, User $professional, AppointmentStatus $status, string $startsAtUtc): Appointment
{
    $start = CarbonImmutable::parse($startsAtUtc, 'UTC');

    return Appointment::factory()->create([
        'clinic_id' => $client->clinic_id,
        'client_id' => $client->id,
        'professional_id' => $professional->id,
        'procedure_id' => Procedure::factory()->create(['clinic_id' => $client->clinic_id])->id,
        'starts_at' => $start,
        'ends_at' => $start->addHour(),
        'status' => $status,
    ]);
}

function clientExportPath(ClientExport $export): string
{
    return "clinics/{$export->clinic_id}/exports/clients/{$export->id}.csv";
}

function clientExportRaw(ClientExport $export): string
{
    $raw = Storage::disk(config('clinical.disk'))->get(clientExportPath($export));

    expect($raw)->toBeString();

    return $raw;
}

function clientExportLines(ClientExport $export): array
{
    $raw = clientExportRaw($export);

    expect($raw)->toStartWith("\xEF\xBB\xBF");

    return array_map(
        fn (string $line): array => str_getcsv($line, ';', '"', ''),
        explode("\r\n", rtrim(substr($raw, 3), "\r\n")),
    );
}

function clientExportBody(ClientExport $export): array
{
    $lines = clientExportLines($export);

    expect($lines[0])->toBe(CLIENT_EXPORT_HEADER);

    return array_slice($lines, 1);
}

function clientExportRow(array $line): array
{
    return array_combine(CLIENT_EXPORT_HEADER, $line);
}

function clientExportAudit(): Collection
{
    return Activity::query()->where('log_name', 'client-exports')->orderBy('id')->get();
}

function clientExportDiskAfterPut(Closure $afterPut): FilesystemAdapter
{
    $name = config('clinical.disk');
    $fake = Storage::disk($name);

    $disk = new class($fake->getDriver(), $fake->getAdapter(), $fake->getConfig(), $afterPut) extends FilesystemAdapter
    {
        // Roda a eliminação no mesmo processo, logo depois do put; a real vem de outro processo e pode cair em qualquer ponto da geração.
        public function __construct($driver, $adapter, array $config, private readonly Closure $afterPut)
        {
            parent::__construct($driver, $adapter, $config);
        }

        public function put($path, $contents, $options = [])
        {
            $written = parent::put($path, $contents, $options);
            ($this->afterPut)();

            return $written;
        }
    };

    Storage::set($name, $disk);

    return $disk;
}

function clientExportDiskRefusingPut(): FilesystemAdapter
{
    $name = config('clinical.disk');
    $fake = Storage::disk($name);

    $disk = new class($fake->getDriver(), $fake->getAdapter(), $fake->getConfig()) extends FilesystemAdapter
    {
        public function put($path, $contents, $options = [])
        {
            return false;
        }
    };

    Storage::set($name, $disk);

    return $disk;
}

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-23 12:00:00', 'UTC'));

    Storage::fake(config('clinical.disk'));

    $this->clinic = Clinic::factory()->create(['timezone' => CLIENT_EXPORT_TZ]);
    $this->owner = clientExportMember($this->clinic->id, 'owner', ['name' => 'Olga Dona']);
    $this->professional = clientExportMember($this->clinic->id, 'professional', ['name' => 'Bruno Esteticista']);

    $this->service = app(ClientExportService::class);
});

it('grava o pedido pendente com o retrato da identidade de quem pediu, o disco e a validade de 24 horas, audita o pedido e só gera o arquivo depois do commit', function (): void {
    $export = DB::transaction(function (): ClientExport {
        $export = $this->service->request($this->owner);

        expect(Storage::disk(config('clinical.disk'))->exists(clientExportPath($export)))->toBeFalse()
            ->and($export->fresh()->status)->toBe(ClientExportStatus::Pending);

        return $export;
    });

    expect($export->fresh())
        ->clinic_id->toBe($this->clinic->id)
        ->requested_by->toBe($this->owner->id)
        ->full_identity->toBeTrue()
        ->disk->toBe(config('clinical.disk'))
        ->expires_at->toEqual(now()->addHours(24))
        ->status->toBe(ClientExportStatus::Ready);

    expect(clientExportAudit()->first())
        ->description->toBe('client_export.requested')
        ->subject_id->toBe($this->clinic->id)
        ->causer_id->toBe($this->owner->id)
        ->and(clientExportAudit()->first()->properties->toArray())->toBe(['export_id' => $export->id]);
});

it('gera o CSV no caminho da clínica com as 14 colunas do contrato, identidade completa, rótulos, datas no fuso da clínica e só atendimentos concluídos, e audita o concluído com a contagem', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-03-02 01:30:00', 'UTC'));
    $patient = clientExportMember($this->clinic->id, 'client', [
        'name' => 'Maria Souza',
        'cpf' => '52998224725',
        'birth_date' => '1990-05-20',
        'phone' => '(48) 99999-0000',
        'email' => 'maria@example.com',
        'gender' => 'female',
        'guardian_name' => 'Joana Souza',
        'guardian_cpf' => '11144477735',
        'is_vip' => true,
    ]);
    $this->travelTo(CarbonImmutable::parse('2026-10-23 12:00:00', 'UTC'));

    clientExportVisit($patient, $this->professional, AppointmentStatus::Pending, '2026-04-01 13:00:00');
    clientExportVisit($patient, $this->professional, AppointmentStatus::Completed, '2026-05-10 15:00:00');
    clientExportVisit($patient, $this->professional, AppointmentStatus::Completed, '2026-08-01 02:00:00');
    clientExportVisit($patient, $this->professional, AppointmentStatus::Cancelled, '2026-09-15 13:00:00');

    $export = $this->service->request($this->owner)->fresh();

    $body = clientExportBody($export);

    expect($body)->toHaveCount(1)
        ->and(clientExportRow($body[0]))->toBe([
            'Nome completo' => 'Maria Souza',
            'CPF' => '529.982.247-25',
            'Data de nascimento' => '20/05/1990',
            'Telefone' => '(48) 99999-0000',
            'E-mail' => 'maria@example.com',
            'Gênero' => 'Feminino',
            'Responsável' => 'Joana Souza',
            'CPF do responsável' => '111.444.777-35',
            'VIP' => 'Sim',
            'Situação' => 'Ativo',
            'Cadastrado em' => '01/03/2026',
            'Primeiro atendimento' => '10/05/2026',
            'Último atendimento' => '31/07/2026',
            'Atendimentos concluídos' => '2',
        ])
        ->and($export)
        ->status->toBe(ClientExportStatus::Ready)
        ->path->toBe(clientExportPath($export))
        ->row_count->toBe(1);

    $completed = clientExportAudit()->last();

    expect($completed)
        ->description->toBe('client_export.completed')
        ->subject_id->toBe($this->clinic->id)
        ->causer_id->toBe($this->owner->id)
        ->and($completed->properties->toArray())->toBe(['export_id' => $export->id, 'row_count' => 1]);
});

it('mascara o CPF do paciente e o do responsável e omite o nascimento quando quem pediu não vê a identidade completa', function (): void {
    clientExportMember($this->clinic->id, 'client', [
        'name' => 'Maria Souza',
        'cpf' => '52998224725',
        'birth_date' => '1990-05-20',
        'guardian_cpf' => '11144477735',
    ]);

    expect($this->professional->can(PermissionName::PatientsViewIdentity->value))->toBeFalse();

    $export = $this->service->request($this->professional)->fresh();

    expect($export->full_identity)->toBeFalse()
        ->and(clientExportRow(clientExportBody($export)[0]))
        ->{'CPF'}->toBe('***.982.247-**')
        ->{'Data de nascimento'}->toBe('')
        ->{'CPF do responsável'}->toBe('***.444.777-**');
});

it('exporta ativos e inativos em ordem alfabética, marca o inativo, e deixa de fora o anonimizado, o excluído e a equipe', function (): void {
    clientExportMember($this->clinic->id, 'client', ['name' => 'Carla Ativa', 'is_vip' => false]);
    clientExportMember($this->clinic->id, 'client', ['name' => 'Ana Inativa', 'is_active' => false]);
    clientExportMember($this->clinic->id, 'client', ['name' => 'Titular anonimizado', 'anonymized_at' => now()->subDay()]);
    clientExportMember($this->clinic->id, 'client', ['name' => 'Beatriz Excluída'])->delete();
    clientExportMember($this->clinic->id, 'receptionist', ['name' => 'Amanda Recepção']);

    $export = $this->service->request($this->owner)->fresh();

    $rows = array_map(clientExportRow(...), clientExportBody($export));

    expect(array_column($rows, 'Nome completo'))->toBe(['Ana Inativa', 'Carla Ativa'])
        ->and(array_column($rows, 'Situação'))->toBe(['Inativo', 'Ativo'])
        ->and($rows[1]['VIP'])->toBe('Não')
        ->and($export->row_count)->toBe(2);
});

it('neutraliza como texto o valor do paciente que abre com gatilho de fórmula', function (): void {
    clientExportMember($this->clinic->id, 'client', [
        'name' => '=HYPERLINK("http://x")',
        'phone' => '+5548999990000',
        'guardian_name' => '-1+1',
        'email' => '@soma@example.com',
    ]);

    $row = clientExportRow(clientExportBody($this->service->request($this->owner)->fresh())[0]);

    expect($row)
        ->{'Nome completo'}->toBe('\'=HYPERLINK("http://x")')
        ->{'Telefone'}->toBe("'+5548999990000")
        ->{'Responsável'}->toBe("'-1+1")
        ->{'E-mail'}->toBe("'@soma@example.com");
});

it('gera só o cabeçalho para a clínica sem pacientes', function (): void {
    $export = $this->service->request($this->owner)->fresh();

    expect(clientExportLines($export))->toBe([CLIENT_EXPORT_HEADER])
        ->and($export)
        ->status->toBe(ClientExportStatus::Ready)
        ->row_count->toBe(0);
});

it('gera na fila, sem usuário autenticado nem clínica corrente, só os pacientes e os atendimentos da clínica do pedido, mesmo com outra clínica cheia', function (): void {
    $other = Clinic::factory()->create(['timezone' => CLIENT_EXPORT_TZ]);
    $foreignProfessional = clientExportMember($other->id, 'professional');
    $foreignPatient = clientExportMember($other->id, 'client', ['name' => 'Aaron Outra Clínica']);
    clientExportVisit($foreignPatient, $foreignProfessional, AppointmentStatus::Completed, '2026-06-01 13:00:00');

    $patient = clientExportMember($this->clinic->id, 'client', ['name' => 'Maria Souza']);
    clientExportVisit($patient, $this->professional, AppointmentStatus::Completed, '2026-07-01 13:00:00');

    Queue::fake();
    $export = $this->service->request($this->owner);
    $job = Queue::pushed(GenerateClientExport::class)->sole();

    app(PermissionRegistrar::class)->setPermissionsTeamId(null);
    expect(auth('api')->user())->toBeNull();

    app()->call([$job, 'handle']);
    $export = $export->fresh();

    $rows = array_map(clientExportRow(...), clientExportBody($export));

    expect(array_column($rows, 'Nome completo'))->toBe(['Maria Souza'])
        ->and($rows[0]['Atendimentos concluídos'])->toBe('1')
        ->and(Storage::disk(config('clinical.disk'))->allFiles("clinics/{$other->id}"))->toBe([]);
});

it('marca o pedido como falho, apaga o arquivo já gravado, registra o erro sem dado de paciente e audita a falha só com o id do pedido', function (): void {
    $this->app->bind(ClientExportAuditRepositoryInterface::class, FailingClientExportCompletionAudit::class);
    clientExportMember($this->clinic->id, 'client', [
        'name' => 'Maria Souza',
        'cpf' => '52998224725',
        'email' => 'maria@example.com',
    ]);
    Log::spy();

    expect(fn () => $this->service->request($this->owner))->toThrow(RuntimeException::class);

    $export = ClientExport::query()->sole();

    expect($export)
        ->status->toBe(ClientExportStatus::Failed)
        ->path->toBeNull()
        ->row_count->toBeNull()
        ->and(Storage::disk(config('clinical.disk'))->allFiles())->toBe([]);

    Log::shouldHaveReceived('error')->withArgs(function (string $message, array $context) use ($export): bool {
        $logged = $message.json_encode(array_diff_key($context, ['exception' => true]));

        return in_array($export->id, $context, true)
            && ! str_contains($logged, 'Maria')
            && ! str_contains($logged, '52998224725')
            && ! str_contains($logged, 'maria@example.com');
    })->once();

    $failed = clientExportAudit()->last();

    expect($failed)
        ->description->toBe('client_export.failed')
        ->subject_id->toBe($this->clinic->id)
        ->causer_id->toBe($this->owner->id)
        ->and(array_keys($failed->properties->toArray()))->each->toBeIn(['export_id', 'row_count'])
        ->and($failed->properties['export_id'])->toBe($export->id);
});

it('lança a falha de gravação dedicada e marca o pedido como falho, sem arquivo, auditando a falha, quando o disco recusa o arquivo', function (): void {
    clientExportMember($this->clinic->id, 'client', ['name' => 'Maria Souza']);
    $disk = clientExportDiskRefusingPut();

    expect(fn () => $this->service->request($this->owner))->toThrow(ClientExportStorageException::class);

    $export = ClientExport::query()->sole();

    expect($export)
        ->status->toBe(ClientExportStatus::Failed)
        ->path->toBeNull()
        ->and($disk->allFiles())->toBe([])
        ->and(clientExportAudit()->last()->description)->toBe('client_export.failed');
});

it('apaga o arquivo recém-gravado e não conclui o pedido quando a eliminação da clínica o leva durante a geração', function (): void {
    clientExportMember($this->clinic->id, 'client', ['name' => 'Maria Souza']);
    Queue::fake();
    $export = $this->service->request($this->owner);
    $job = Queue::pushed(GenerateClientExport::class)->sole();
    $disk = clientExportDiskAfterPut(fn () => DB::table('client_exports')->where('id', $export->id)->delete());

    app()->call([$job, 'handle']);

    expect($disk->allFiles())->toBe([])
        ->and(ClientExport::query()->whereKey($export->id)->exists())->toBeFalse()
        ->and(clientExportAudit()->pluck('description')->all())->not->toContain('client_export.completed');
});

it('apaga do disco clínico o arquivo do pedido que a eliminação da clínica já levou quando o job falha, sem tocar nos vizinhos', function (): void {
    $disk = Storage::disk(config('clinical.disk'));
    $goneId = (string) Str::uuid();
    $neighbourId = (string) Str::uuid();
    $disk->put("clinics/{$this->clinic->id}/exports/clients/{$goneId}.csv", 'Nome completo');
    $disk->put("clinics/{$this->clinic->id}/exports/clients/{$neighbourId}.csv", 'Nome completo');

    (new GenerateClientExport($this->clinic->id, $goneId))->failed(new RuntimeException('interrompido'));

    $disk->assertMissing("clinics/{$this->clinic->id}/exports/clients/{$goneId}.csv");
    $disk->assertExists("clinics/{$this->clinic->id}/exports/clients/{$neighbourId}.csv");
});
