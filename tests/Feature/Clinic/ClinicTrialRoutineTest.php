<?php

declare(strict_types=1);

use App\DTOs\Billing\ManualSubscriptionGrant;
use App\Enums\ClientExportStatus;
use App\Enums\ClientImportStatus;
use App\Enums\ClinicAccessStatus;
use App\Enums\OperatorAlertType;
use App\Enums\PlanCode;
use App\Enums\TrialRoutineOutcome;
use App\Models\Appointment;
use App\Models\ClientDocument;
use App\Models\ClientExport;
use App\Models\ClientImport;
use App\Models\ClientImportRow;
use App\Models\Clinic;
use App\Models\ClinicalRecord;
use App\Models\ClinicalRecordPhoto;
use App\Models\ClinicSubscription;
use App\Models\Commission;
use App\Models\ConflictBlockedEvent;
use App\Models\Equipment;
use App\Models\PendingFileDeletion;
use App\Models\Procedure;
use App\Models\ProfessionalAbsence;
use App\Models\UndeliverableAddress;
use App\Models\User;
use App\Notifications\OperatorAlertNotification;
use App\Notifications\TrialDeletionWarningNotification;
use App\Notifications\TrialEndedNotification;
use App\Notifications\TrialEndingNotification;
use App\Repositories\Contracts\ClinicPurgeRepositoryInterface;
use App\Repositories\Contracts\ClinicRepositoryInterface;
use App\Repositories\Contracts\PendingFileDeletionRepositoryInterface;
use App\Repositories\Contracts\UndeliverableAddressRepositoryInterface;
use App\Repositories\Eloquent\ClinicPurgeRepository;
use App\Repositories\Eloquent\ClinicRepository;
use App\Repositories\Eloquent\PendingFileDeletionRepository;
use App\Services\Clinic\ClinicTrialService;
use App\Services\Mail\DeliverabilityGuard;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Passport\ClientRepository;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

const ROUTINE_START = '2027-01-04 10:00:00';

const ROUTINE_OPERATOR_EMAIL = 'operacao@luxclin.test';

beforeEach(function (): void {
    Notification::fake();
    Storage::fake(config('clinical.disk'));
    $this->travelTo(routineDay(0));
});

function routineDay(int $days): CarbonImmutable
{
    return CarbonImmutable::parse(ROUTINE_START, 'UTC')->addDays($days);
}

function runTrialRoutine(): void
{
    test()->artisan('clinic:process-trials')->assertSuccessful();
}

function routineStaff(Clinic $clinic, string $role, array $attributes = []): User
{
    app(PermissionRegistrar::class)->setPermissionsTeamId($clinic->id);
    $user = User::factory()->create(['clinic_id' => $clinic->id, ...$attributes]);
    $user->assignRole($role);

    return $user;
}

function routineOperatorAlerts(OperatorAlertType $type): int
{
    return Notification::sent(
        new AnonymousNotifiable,
        OperatorAlertNotification::class,
        fn (OperatorAlertNotification $notification): bool => $notification->toMail()->subject === "[Luxclin] {$type->title()}",
    )->count();
}

function routineTrialLog(Clinic $clinic, string $description): int
{
    return Activity::query()
        ->where('log_name', 'trial')
        ->where('subject_id', $clinic->id)
        ->where('description', $description)
        ->count();
}

function populateClinicForPurge(Clinic $clinic): array
{
    $disk = config('clinical.disk');
    $owner = routineStaff($clinic, 'owner');
    $professional = routineStaff($clinic, 'professional');
    $client = routineStaff($clinic, 'client');
    routineStaff($clinic, 'receptionist')->delete();

    $procedure = Procedure::factory()->create(['clinic_id' => $clinic->id]);
    $equipment = Equipment::factory()->create(['clinic_id' => $clinic->id]);
    $appointment = Appointment::factory()->create([
        'clinic_id' => $clinic->id,
        'client_id' => $client->id,
        'professional_id' => $professional->id,
        'procedure_id' => $procedure->id,
    ]);
    DB::table('appointment_equipment')->insert([
        'appointment_id' => $appointment->id,
        'equipment_id' => $equipment->id,
        'starts_at' => $appointment->starts_at,
        'ends_at' => $appointment->ends_at,
        'occupies_agenda' => true,
    ]);
    $record = ClinicalRecord::factory()->create([
        'clinic_id' => $clinic->id,
        'appointment_id' => $appointment->id,
        'client_id' => $client->id,
        'professional_id' => $professional->id,
    ]);
    $photo = ClinicalRecordPhoto::factory()->create([
        'clinic_id' => $clinic->id,
        'clinical_record_id' => $record->id,
        'disk' => $disk,
        'path' => "clinical-records/{$record->id}/foto.jpg",
        'thumbnail_path' => "clinical-records/{$record->id}/thumb_foto.jpg",
    ]);
    $document = ClientDocument::factory()->create([
        'clinic_id' => $clinic->id,
        'client_id' => $client->id,
        'disk' => $disk,
        'path' => "client-documents/{$client->id}/termo.pdf",
    ]);
    Commission::factory()->create([
        'clinic_id' => $clinic->id,
        'appointment_id' => $appointment->id,
        'professional_id' => $professional->id,
        'procedure_id' => $procedure->id,
    ]);
    ConflictBlockedEvent::factory()->create(['clinic_id' => $clinic->id, 'actor_id' => $owner->id]);
    $readyExport = ClientExport::factory()->create([
        'clinic_id' => $clinic->id,
        'requested_by' => $owner->id,
        'status' => ClientExportStatus::Ready,
        'disk' => $disk,
    ]);
    $readyExport->update(['path' => "clinics/{$clinic->id}/exports/clients/{$readyExport->id}.csv"]);
    $orphanExport = ClientExport::factory()->create([
        'clinic_id' => $clinic->id,
        'requested_by' => $owner->id,
        'status' => ClientExportStatus::Processing,
        'disk' => $disk,
        'path' => null,
    ]);
    ClientExport::factory()->create([
        'clinic_id' => $clinic->id,
        'requested_by' => $owner->id,
        'status' => ClientExportStatus::Pending,
        'disk' => $disk,
    ]);
    $import = ClientImport::factory()->create([
        'clinic_id' => $clinic->id,
        'requested_by' => $owner->id,
        'status' => ClientImportStatus::Completed,
        'disk' => $disk,
    ]);
    ClientImportRow::factory()->create(['client_import_id' => $import->id, 'clinic_id' => $clinic->id, 'line' => 2]);
    $record->delete();

    $files = [
        $photo->path,
        $photo->thumbnail_path,
        $document->path,
        $readyExport->path,
        "clinics/{$clinic->id}/exports/clients/{$orphanExport->id}.csv",
        "clinics/{$clinic->id}/imports/clients/{$import->id}/source.csv",
        "clinics/{$clinic->id}/imports/clients/{$import->id}/report.csv",
    ];
    foreach ($files as $path) {
        Storage::disk($disk)->put($path, 'conteúdo');
    }

    $oauthClient = app(ClientRepository::class)->createPasswordGrantClient('Teste', 'users');
    $accessTokenId = Str::random(80);
    DB::table('oauth_access_tokens')->insert([
        'id' => $accessTokenId, 'user_id' => $owner->id, 'client_id' => $oauthClient->id,
        'revoked' => false, 'expires_at' => now()->addHour(),
    ]);
    DB::table('oauth_refresh_tokens')->insert([
        'id' => Str::random(80), 'access_token_id' => $accessTokenId, 'revoked' => false, 'expires_at' => now()->addDays(7),
    ]);
    DB::table('oauth_refresh_token_rotations')->insert([
        'refresh_token_id' => Str::random(80), 'family_id' => Str::uuid(), 'access_token_id' => $accessTokenId, 'rotated_at' => now(),
    ]);
    DB::table('oauth_auth_codes')->insert([
        'id' => Str::random(80), 'user_id' => $owner->id, 'client_id' => $oauthClient->id, 'revoked' => false,
    ]);
    DB::table('oauth_device_codes')->insert([
        'id' => Str::random(80), 'user_id' => $owner->id, 'client_id' => $oauthClient->id,
        'user_code' => Str::random(8), 'scopes' => '[]', 'revoked' => false,
    ]);
    DB::table('sessions')->insert([
        'id' => Str::random(40), 'user_id' => $owner->id, 'payload' => 'sessão', 'last_activity' => now()->timestamp,
    ]);
    DB::table('password_reset_tokens')->insert(['email' => $owner->email, 'token' => 'token', 'created_at' => now()]);
    activity()->causedBy($owner)->log('ação do owner');

    $users = User::withTrashed()->where('clinic_id', $clinic->id)->get(['id', 'email']);

    return [
        'owner' => $owner,
        'files' => $files,
        'user_ids' => $users->pluck('id')->all(),
        'emails' => $users->pluck('email')->all(),
        'subject_ids' => routineSubjectIds($clinic->id),
    ];
}

function routineClinicScopedTables(): array
{
    return DB::table('information_schema.columns')
        ->where('table_schema', 'public')
        ->where('column_name', 'clinic_id')
        ->pluck('table_name')
        ->all();
}

function routineSubjectIds(string $clinicId): array
{
    $uuidTables = DB::table('information_schema.columns')
        ->where('table_schema', 'public')
        ->where('column_name', 'id')
        ->where('data_type', 'uuid')
        ->whereIn('table_name', routineClinicScopedTables())
        ->pluck('table_name');

    return $uuidTables
        ->flatMap(fn (string $table) => DB::table($table)->where('clinic_id', $clinicId)->pluck('id'))
        ->push($clinicId)
        ->all();
}

function routineFootprint(string $clinicId, array $data): array
{
    $counts = [];
    foreach (routineClinicScopedTables() as $table) {
        $counts[$table] = DB::table($table)->where('clinic_id', $clinicId)->count();
    }

    $userIds = $data['user_ids'];
    $accessTokenIds = DB::table('oauth_access_tokens')->whereIn('user_id', $userIds)->pluck('id');

    return [
        ...$counts,
        'clinics' => DB::table('clinics')->where('id', $clinicId)->count(),
        'users_by_id' => DB::table('users')->whereIn('id', $userIds)->count(),
        'appointment_equipment' => DB::table('appointment_equipment')
            ->whereIn('appointment_id', DB::table('appointments')->where('clinic_id', $clinicId)->select('id'))
            ->count(),
        'oauth_access_tokens' => $accessTokenIds->count(),
        'oauth_refresh_tokens' => DB::table('oauth_refresh_tokens')->whereIn('access_token_id', $accessTokenIds)->count(),
        'oauth_refresh_token_rotations' => DB::table('oauth_refresh_token_rotations')->whereIn('access_token_id', $accessTokenIds)->count(),
        'oauth_auth_codes' => DB::table('oauth_auth_codes')->whereIn('user_id', $userIds)->count(),
        'oauth_device_codes' => DB::table('oauth_device_codes')->whereIn('user_id', $userIds)->count(),
        'sessions' => DB::table('sessions')->whereIn('user_id', $userIds)->count(),
        'password_reset_tokens' => DB::table('password_reset_tokens')->whereIn('email', $data['emails'])->count(),
        'activity_log' => DB::table('activity_log')
            ->where(fn ($query) => $query
                ->whereIn('causer_id', $userIds)
                ->orWhereIn('subject_id', $data['subject_ids']))
            ->count(),
    ];
}

function physicallyDeletedHistory(Clinic $clinic): array
{
    $client = routineStaff($clinic, 'client');
    $professional = routineStaff($clinic, 'professional');
    $appointment = Appointment::factory()->create([
        'clinic_id' => $clinic->id,
        'client_id' => $client->id,
        'professional_id' => $professional->id,
        'procedure_id' => Procedure::factory()->create(['clinic_id' => $clinic->id])->id,
    ]);
    $record = ClinicalRecord::factory()->create([
        'clinic_id' => $clinic->id,
        'appointment_id' => $appointment->id,
        'client_id' => $client->id,
        'professional_id' => $professional->id,
    ]);

    $deleted = [
        ClinicalRecordPhoto::factory()->create(['clinic_id' => $clinic->id, 'clinical_record_id' => $record->id]),
        ClientDocument::factory()->create(['clinic_id' => $clinic->id, 'client_id' => $client->id]),
        ProfessionalAbsence::factory()->create(['clinic_id' => $clinic->id, 'user_id' => $professional->id]),
    ];

    foreach ($deleted as $model) {
        $model->delete();
    }

    return array_map(fn ($model): string => $model->id, $deleted);
}

function historyOf(array $subjectIds): array
{
    return Activity::query()
        ->whereIn('subject_id', $subjectIds)
        ->get()
        ->groupBy('subject_id')
        ->map->count()
        ->all();
}

function clinicDueForPurge(): Clinic
{
    return Clinic::factory()->create([
        'access_status' => ClinicAccessStatus::TrialExpired,
        'trial_ends_at' => now()->subDays(90),
        'trial_deletion_warned_at' => now()->subDays(7),
    ]);
}

function clinicAwaitingWarning(int $daysSinceTrialEnded): Clinic
{
    return Clinic::factory()->create([
        'access_status' => ClinicAccessStatus::TrialExpired,
        'trial_ends_at' => now()->subDays($daysSinceTrialEnded),
    ]);
}

function routineUnreachable(User $user): User
{
    UndeliverableAddress::factory()->create(['address' => $user->email]);

    return $user;
}

function failFirstWarningMarkWrite(): void
{
    app()->instance(ClinicRepositoryInterface::class, new class extends ClinicRepository
    {
        // Lança uma única vez, logo depois de gravar a marca do aviso e antes do evento na trilha, como um erro no meio da transação; não reproduz o commit que falha nem a conexão que cai.
        private bool $failed = false;

        public function update(Clinic $clinic, array $data): Clinic
        {
            $updated = parent::update($clinic, $data);

            if (! $this->failed && ($data['trial_deletion_warned_at'] ?? null) !== null) {
                $this->failed = true;

                throw new RuntimeException('falha ao gravar a marca do aviso');
            }

            return $updated;
        }
    });
}

function duringWarningDispatch(Closure $interruption): void
{
    app()->bind(DeliverabilityGuard::class, fn () => new class(app(UndeliverableAddressRepositoryInterface::class), $interruption) extends DeliverabilityGuard
    {
        // Age quando o despacho do aviso confere o endereço: depois da escolha do destinatário, antes de o e-mail entrar na fila. Não reproduz outro processo concorrendo; o fato intercalado cai nesse ponto por construção.
        public function __construct(UndeliverableAddressRepositoryInterface $addresses, private readonly Closure $interruption)
        {
            parent::__construct($addresses);
        }

        public function allows(string $address, string $notification): bool
        {
            if ($notification === TrialDeletionWarningNotification::class) {
                ($this->interruption)();
            }

            return parent::allows($address, $notification);
        }
    });
}

function refuseWarningMailDispatch(): void
{
    config([
        'mail.default' => 'smtp',
        'mail.mailers.smtp.url' => null,
        'mail.mailers.smtp.host' => 'smtp.resend.com',
        'app.frontend_url' => 'http://localhost:3000',
    ]);
}

function refusingClinicalDisk(): FilesystemAdapter
{
    $name = config('clinical.disk');
    $fake = Storage::disk($name);

    $disk = new class($fake->getDriver(), $fake->getAdapter(), $fake->getConfig()) extends FilesystemAdapter
    {
        // Recusa como o disco real com `throw` desligado: apaga os outros caminhos e devolve falso. Não reproduz o disco que lança exceção.
        public array $refused = [];

        public function delete($paths)
        {
            $paths = is_array($paths) ? $paths : func_get_args();
            $accepted = array_values(array_diff($paths, $this->refused));

            $deleted = $accepted === [] || parent::delete($accepted);

            return $deleted && count($accepted) === count($paths);
        }
    };

    Storage::set($name, $disk);

    return $disk;
}

function routinePurgedCounts(): array
{
    return Activity::query()
        ->where('log_name', 'trial')
        ->where('description', 'purged')
        ->sole()
        ->properties['counts'];
}

describe('vencimento', function (): void {
    it('vence o teste no fim do prazo e registra a transição, sem mexer antes disso', function (): void {
        $clinic = Clinic::factory()->trial()->create();

        $this->travelTo(routineDay(14)->subMinute());
        runTrialRoutine();
        expect($clinic->fresh()->access_status)->toBe(ClinicAccessStatus::Trial)
            ->and(routineTrialLog($clinic, 'expired'))->toBe(0);

        $this->travelTo(routineDay(14));
        runTrialRoutine();
        expect($clinic->fresh()->access_status)->toBe(ClinicAccessStatus::TrialExpired)
            ->and(routineTrialLog($clinic, 'expired'))->toBe(1);
    });

    it('vence o teste mesmo com o aviso do fim do teste recusado no despacho, e termina com falha apontando o aviso', function (): void {
        $clinic = Clinic::factory()->trial()->create();
        $owner = routineStaff($clinic, 'owner');
        refuseWarningMailDispatch();

        $this->travelTo(routineDay(14));
        $this->artisan('clinic:process-trials')
            ->expectsOutputToContain(TrialRoutineOutcome::ExpiredNoticeFailed->label())
            ->assertFailed();

        expect($clinic->fresh()->access_status)->toBe(ClinicAccessStatus::TrialExpired)
            ->and(routineTrialLog($clinic, 'expired'))->toBe(1)
            ->and(clinicNoticesSentTo($owner))->toBe([]);
    });
});

describe('aviso de eliminação', function (): void {
    it('avisa todos os owners ativos e nenhum outro papel, sete dias antes da eliminação e uma única vez, com a data da eliminação', function (): void {
        $clinic = Clinic::factory()->trial()->create();
        $owner = routineStaff($clinic, 'owner');
        $newerOwner = routineStaff($clinic, 'owner', ['created_at' => routineDay(1)]);
        $admin = routineStaff($clinic, 'admin');
        $professional = routineStaff($clinic, 'professional');

        $this->travelTo(routineDay(97)->subMinute());
        runTrialRoutine();
        Notification::assertSentTimes(TrialDeletionWarningNotification::class, 0);
        expect($clinic->fresh()->trial_deletion_warned_at)->toBeNull();

        $this->travelTo(routineDay(97));
        $this->artisan('clinic:process-trials')
            ->expectsOutputToContain(TrialRoutineOutcome::Warned->label())
            ->assertSuccessful();
        runTrialRoutine();

        Notification::assertSentToTimes($owner, TrialDeletionWarningNotification::class, 1);
        Notification::assertSentToTimes($newerOwner, TrialDeletionWarningNotification::class, 1);
        Notification::assertNotSentTo($admin, TrialDeletionWarningNotification::class);
        Notification::assertNotSentTo($professional, TrialDeletionWarningNotification::class);
        Notification::assertSentTo(
            $owner,
            TrialDeletionWarningNotification::class,
            fn (TrialDeletionWarningNotification $notification): bool => str_contains($notification->toMail()->subject, '18/04/2027'),
        );
        expect($clinic->fresh()->trial_deletion_warned_at->equalTo(routineDay(97)))->toBeTrue()
            ->and(routineTrialLog($clinic, 'deletion_warned'))->toBe(1);
    });

    it('pula o owner desativado, mesmo o mais antigo, e avisa o owner ativo', function (): void {
        $clinic = Clinic::factory()->trial()->create();
        routineStaff($clinic, 'owner', ['is_active' => false, 'created_at' => routineDay(-30)]);
        $activeOwner = routineStaff($clinic, 'owner');
        routineStaff($clinic, 'admin');

        $this->travelTo(routineDay(97));
        runTrialRoutine();

        Notification::assertSentTimes(TrialDeletionWarningNotification::class, 1);
        Notification::assertSentTo($activeOwner, TrialDeletionWarningNotification::class);
    });

    it('avisa um admin ativo quando nenhum owner ativo recebe e-mail, e elimina na data avisada', function (Closure $owners): void {
        $clinic = Clinic::factory()->trial()->create();
        $owners($clinic);
        $admin = routineStaff($clinic, 'admin');

        $this->travelTo(routineDay(97));
        $this->artisan('clinic:process-trials')
            ->expectsOutputToContain(TrialRoutineOutcome::WarnedAdmin->label())
            ->assertSuccessful();

        Notification::assertSentTimes(TrialDeletionWarningNotification::class, 1);
        Notification::assertSentTo(
            $admin,
            TrialDeletionWarningNotification::class,
            fn (TrialDeletionWarningNotification $notification): bool => str_contains($notification->toMail()->subject, '18/04/2027'),
        );
        expect($clinic->fresh()->trial_deletion_warned_at->equalTo(routineDay(97)))->toBeTrue();

        $this->travelTo(routineDay(104));
        runTrialRoutine();

        expect(Clinic::withTrashed()->whereKey($clinic->id)->exists())->toBeFalse();
    })->with([
        'sem owner' => [fn (Clinic $clinic) => routineStaff($clinic, 'professional')],
        'owner com e-mail bloqueado' => [fn (Clinic $clinic) => routineUnreachable(routineStaff($clinic, 'owner'))],
        'só owner desativado' => [fn (Clinic $clinic) => routineStaff($clinic, 'owner', ['is_active' => false])],
    ]);

    it('retém sem avisar nem eliminar a clínica sem owner ou admin ativo que receba e-mail, e alerta o operador uma vez por dia', function (Closure $staff): void {
        config(['billing.operator_alert_email' => ROUTINE_OPERATOR_EMAIL]);
        $clinic = Clinic::factory()->trial()->create();
        $staff($clinic);
        $neighbour = Clinic::factory()->create();
        routineStaff($neighbour, 'owner');
        routineStaff($neighbour, 'admin');

        $this->travelTo(routineDay(97));
        $this->artisan('clinic:process-trials')
            ->expectsOutputToContain(TrialRoutineOutcome::Retained->label())
            ->assertSuccessful();
        runTrialRoutine();
        $this->travelTo(routineDay(300));
        runTrialRoutine();

        $personalData = [
            $clinic->name, $clinic->document, $clinic->email,
            ...User::withTrashed()->where('clinic_id', $clinic->id)->pluck('email')->all(),
        ];

        Notification::assertSentTimes(TrialDeletionWarningNotification::class, 0);
        expect(routineOperatorAlerts(OperatorAlertType::TrialClinicRetained))->toBe(2)
            ->and(routineOperatorAlerts(OperatorAlertType::ClinicNoticeUndelivered))->toBe(1);
        Notification::assertSentOnDemand(
            OperatorAlertNotification::class,
            function (OperatorAlertNotification $notification, array $channels, AnonymousNotifiable $notifiable) use ($clinic, $personalData): bool {
                $mail = json_encode($notification->toMail()->toArray(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

                return $notifiable->routes['mail'] === ROUTINE_OPERATOR_EMAIL
                    && str_contains($mail, $clinic->id)
                    && collect($personalData)->filter()->every(fn (string $data): bool => ! str_contains($mail, $data));
            },
        );
        expect(Clinic::query()->whereKey($clinic->id)->exists())->toBeTrue()
            ->and($clinic->fresh()->trial_deletion_warned_at)->toBeNull()
            ->and(routineTrialLog($clinic, 'deletion_warned'))->toBe(0);
    })->with([
        'sem owner nem admin' => [fn (Clinic $clinic) => routineStaff($clinic, 'professional')],
        'owner com e-mail bloqueado e sem admin' => [fn (Clinic $clinic) => routineUnreachable(routineStaff($clinic, 'owner'))],
        'só admin desativado' => [fn (Clinic $clinic) => routineStaff($clinic, 'admin', ['is_active' => false])],
    ]);

    it('lista como retida só a clínica com o aviso devido e ninguém que o receba', function (): void {
        $retained = clinicAwaitingWarning(100);
        routineUnreachable(routineStaff($retained, 'owner'));
        routineStaff($retained, 'owner', ['is_active' => false]);
        routineStaff($retained, 'admin', ['is_active' => false]);
        $reachable = clinicAwaitingWarning(100);
        routineUnreachable(routineStaff($reachable, 'owner'));
        routineStaff($reachable, 'admin');
        $notDue = clinicAwaitingWarning(10);
        routineStaff($notDue, 'professional');

        $this->artisan('clinic:retained-trials')
            ->expectsOutputToContain($retained->id)
            ->doesntExpectOutputToContain($reachable->id)
            ->doesntExpectOutputToContain($notDue->id)
            ->assertSuccessful();
    });

    it('com o e-mail já despachado e a gravação da marca falhando, termina com falha sem marca e repete e grava o aviso no dia seguinte', function (): void {
        $clinic = Clinic::factory()->trial()->create();
        $owner = routineStaff($clinic, 'owner');
        failFirstWarningMarkWrite();

        $this->travelTo(routineDay(97));
        $this->artisan('clinic:process-trials')
            ->expectsOutputToContain(TrialRoutineOutcome::Failed->label())
            ->assertFailed();

        Notification::assertSentToTimes($owner, TrialDeletionWarningNotification::class, 1);
        expect($clinic->fresh()->trial_deletion_warned_at)->toBeNull()
            ->and(routineTrialLog($clinic, 'deletion_warned'))->toBe(0);

        $this->travelTo(routineDay(98));
        runTrialRoutine();

        Notification::assertSentToTimes($owner, TrialDeletionWarningNotification::class, 2);
        expect($clinic->fresh()->trial_deletion_warned_at->equalTo(routineDay(98)))->toBeTrue()
            ->and(routineTrialLog($clinic, 'deletion_warned'))->toBe(1);
    });

    it('com o despacho caindo depois do primeiro destinatário, grava a marca, termina com falha apontando o envio parcial e não repete o aviso no dia seguinte', function (): void {
        $clinic = Clinic::factory()->trial()->create();
        routineStaff($clinic, 'owner');
        routineStaff($clinic, 'owner', ['created_at' => routineDay(1)]);
        routineStaff($clinic, 'owner', ['created_at' => routineDay(2)]);
        $dispatches = 0;
        duringWarningDispatch(function () use (&$dispatches): void {
            if (++$dispatches === 2) {
                throw new RuntimeException('transporte de e-mail caiu');
            }
        });

        $this->travelTo(routineDay(97));
        $this->artisan('clinic:process-trials')
            ->expectsOutputToContain(TrialRoutineOutcome::WarnedPartially->label())
            ->assertFailed();

        Notification::assertSentTimes(TrialDeletionWarningNotification::class, 1);
        expect($clinic->fresh()->trial_deletion_warned_at->equalTo(routineDay(97)))->toBeTrue();

        $this->travelTo(routineDay(98));
        runTrialRoutine();

        Notification::assertSentTimes(TrialDeletionWarningNotification::class, 1);
    });

    it('não grava a marca nem registra o aviso na trilha quando o despacho do e-mail falha', function (): void {
        $clinic = Clinic::factory()->trial()->create();
        routineStaff($clinic, 'owner');
        refuseWarningMailDispatch();

        $this->travelTo(routineDay(97));
        $this->artisan('clinic:process-trials')
            ->expectsOutputToContain(TrialRoutineOutcome::Failed->label())
            ->assertFailed();

        expect($clinic->fresh()->trial_deletion_warned_at)->toBeNull()
            ->and(routineTrialLog($clinic, 'deletion_warned'))->toBe(0);
    });

    it('não despacha nem grava a marca quando o endereço escolhido é bloqueado antes do despacho', function (): void {
        $clinic = Clinic::factory()->trial()->create();
        $owner = routineStaff($clinic, 'owner');
        duringWarningDispatch(fn () => routineUnreachable($owner));

        $this->travelTo(routineDay(97));
        $this->artisan('clinic:process-trials')
            ->expectsOutputToContain(TrialRoutineOutcome::Unchanged->label())
            ->assertSuccessful();

        Notification::assertSentTimes(TrialDeletionWarningNotification::class, 0);
        expect($clinic->fresh()->trial_deletion_warned_at)->toBeNull()
            ->and(routineTrialLog($clinic, 'deletion_warned'))->toBe(0);
    });

    it('não grava a marca da clínica convertida durante o despacho do aviso', function (): void {
        $clinic = Clinic::factory()->trial()->create();
        routineStaff($clinic, 'owner');
        duringWarningDispatch(fn () => app(ClinicTrialService::class)->convert($clinic->document, new ManualSubscriptionGrant(PlanCode::Profissional, null, null)));

        $this->travelTo(routineDay(97));
        $this->artisan('clinic:process-trials')
            ->expectsOutputToContain(TrialRoutineOutcome::WarnedUnrecorded->label())
            ->assertSuccessful();

        expect($clinic->fresh()->access_status)->toBe(ClinicAccessStatus::Active)
            ->and($clinic->fresh()->trial_deletion_warned_at)->toBeNull()
            ->and(routineTrialLog($clinic, 'deletion_warned'))->toBe(0);
    });

    it('termina com falha apontando o envio parcial sem marca quando o despacho cai depois do primeiro destinatário e a clínica assina antes da marca', function (): void {
        $clinic = Clinic::factory()->trial()->create();
        routineStaff($clinic, 'owner');
        routineStaff($clinic, 'owner', ['created_at' => routineDay(1)]);
        $dispatches = 0;
        duringWarningDispatch(function () use (&$dispatches, $clinic): void {
            if (++$dispatches === 1) {
                app(ClinicTrialService::class)->convert($clinic->document, new ManualSubscriptionGrant(PlanCode::Profissional, null, null));

                return;
            }

            throw new RuntimeException('transporte de e-mail caiu');
        });

        $this->travelTo(routineDay(97));
        $this->artisan('clinic:process-trials')
            ->expectsOutputToContain(TrialRoutineOutcome::WarnedPartiallyUnrecorded->label())
            ->assertFailed();

        Notification::assertSentTimes(TrialDeletionWarningNotification::class, 1);
        expect($clinic->fresh()->access_status)->toBe(ClinicAccessStatus::Active)
            ->and($clinic->fresh()->trial_deletion_warned_at)->toBeNull()
            ->and(routineTrialLog($clinic, 'deletion_warned'))->toBe(0);
    });
});

describe('eliminação', function (): void {
    it('elimina no centésimo quarto dia e não na véspera', function (): void {
        $clinic = Clinic::factory()->trial()->create();
        routineStaff($clinic, 'owner');

        $this->travelTo(routineDay(97));
        runTrialRoutine();

        $this->travelTo(routineDay(103)->addHours(23));
        runTrialRoutine();
        expect(Clinic::query()->whereKey($clinic->id)->exists())->toBeTrue();

        $this->travelTo(routineDay(104));
        runTrialRoutine();
        expect(Clinic::withTrashed()->whereKey($clinic->id)->exists())->toBeFalse();
    });

    it('com o aviso atrasado, elimina só sete dias depois do aviso real e informa essa data', function (): void {
        $clinic = Clinic::factory()->create([
            'access_status' => ClinicAccessStatus::Trial,
            'trial_ends_at' => routineDay(-200),
        ]);
        $owner = routineStaff($clinic, 'owner');

        runTrialRoutine();
        Notification::assertSentTo(
            $owner,
            TrialDeletionWarningNotification::class,
            fn (TrialDeletionWarningNotification $notification): bool => str_contains($notification->toMail()->subject, '11/01/2027'),
        );

        $this->travelTo(routineDay(7)->subMinute());
        runTrialRoutine();
        expect(Clinic::query()->whereKey($clinic->id)->exists())->toBeTrue();

        $this->travelTo(routineDay(7));
        runTrialRoutine();
        expect(Clinic::withTrashed()->whereKey($clinic->id)->exists())->toBeFalse();
    });

    it('apaga banco e arquivos só da clínica eliminada e preserva o papel global de cliente', function (): void {
        $disk = Storage::disk(config('clinical.disk'));
        $purged = clinicDueForPurge();
        $kept = Clinic::factory()->create([
            'access_status' => ClinicAccessStatus::TrialExpired,
            'trial_ends_at' => now()->subDays(60),
        ]);
        $purgedData = populateClinicForPurge($purged);
        $keptData = populateClinicForPurge($kept);
        $keptBefore = routineFootprint($kept->id, $keptData);

        runTrialRoutine();

        expect(array_filter(routineFootprint($purged->id, $purgedData)))->toBe([])
            ->and(routineFootprint($kept->id, $keptData))->toBe($keptBefore)
            ->and(collect($keptBefore)->only([
                'users', 'appointments', 'appointment_equipment', 'clinical_record_photos', 'client_documents', 'client_exports',
                'client_imports', 'client_import_rows',
                'commissions', 'conflict_blocked_events', 'roles', 'model_has_roles', 'oauth_access_tokens', 'oauth_refresh_tokens',
                'oauth_refresh_token_rotations', 'oauth_auth_codes', 'oauth_device_codes', 'sessions',
                'password_reset_tokens', 'activity_log',
            ])->every(fn (int $count): bool => $count > 0))->toBeTrue()
            ->and(Role::query()->whereNull('clinic_id')->where('name', 'client')->exists())->toBeTrue();

        foreach ($purgedData['files'] as $path) {
            $disk->assertMissing($path);
        }
        foreach ($keptData['files'] as $path) {
            $disk->assertExists($path);
        }
    });

    it('apaga o histórico de foto, documento e ausência já apagados antes e preserva o da clínica vizinha', function (): void {
        $purged = clinicDueForPurge();
        $kept = Clinic::factory()->create([
            'access_status' => ClinicAccessStatus::TrialExpired,
            'trial_ends_at' => now()->subDays(60),
        ]);
        $purgedSubjects = physicallyDeletedHistory($purged);
        $keptSubjects = physicallyDeletedHistory($kept);
        $neighbourEntry = activity()
            ->withProperties(['attributes' => ['clinic_id' => $kept->id, 'origem' => $purged->id]])
            ->log("importado de {$purged->id}");
        $keptBefore = historyOf($keptSubjects);

        expect(historyOf($purgedSubjects))->toHaveCount(3);

        runTrialRoutine();

        expect(historyOf($purgedSubjects))->toBe([])
            ->and($keptBefore)->toHaveCount(3)
            ->and(historyOf($keptSubjects))->toBe($keptBefore)
            ->and(Activity::query()->whereKey($neighbourEntry->id)->exists())->toBeTrue();
    });

    it('registra a eliminação na trilha sem sujeito e sem dado pessoal', function (): void {
        $clinic = clinicDueForPurge();
        $owner = routineStaff($clinic, 'owner');
        $client = routineStaff($clinic, 'client');

        runTrialRoutine();

        $log = Activity::query()->where('log_name', 'trial')->where('description', 'purged')->get();
        expect($log)->toHaveCount(1)
            ->and($log[0]->subject_id)->toBeNull()
            ->and($log[0]->causer_id)->toBeNull()
            ->and($log[0]->properties['clinic_id'])->toBe($clinic->id);

        $properties = json_encode($log[0]->properties, JSON_UNESCAPED_UNICODE);
        foreach ([$clinic->name, $clinic->document, $clinic->email, $owner->name, $owner->email, $client->name, $client->email] as $personalData) {
            expect($properties)->not->toContain($personalData);
        }
    });

    it('deixa pendente o arquivo que o storage recusa, conta no evento só o que saiu e o apaga na rodada em que o storage aceita', function (): void {
        $clinic = clinicDueForPurge();
        [$photo, $thumbnail, $refused, $export, $orphanExport] = populateClinicForPurge($clinic)['files'];
        $disk = refusingClinicalDisk();
        $disk->refused = [$refused];

        runTrialRoutine();

        expect(routinePurgedCounts())->toMatchArray(['files' => 7, 'files_pending' => 1])
            ->and(PendingFileDeletion::query()->pluck('path')->all())->toBe([$refused]);
        $disk->assertMissing([$photo, $thumbnail, $export, $orphanExport]);
        $disk->assertExists($refused);
        $attemptsAfterPurge = PendingFileDeletion::query()->sole()->attempts;

        $this->travelTo(routineDay(1));
        runTrialRoutine();

        expect(PendingFileDeletion::query()->sole()->attempts)->toBeGreaterThan($attemptsAfterPurge);
        $disk->assertExists($refused);

        $disk->refused = [];
        $this->travelTo(routineDay(2));
        runTrialRoutine();

        $disk->assertMissing($refused);
        expect(PendingFileDeletion::query()->exists())->toBeFalse();
    });

    it('não elimina a clínica convertida depois do aviso e mantém todos os dados', function (): void {
        $clinic = Clinic::factory()->trial()->create();
        $data = populateClinicForPurge($clinic);

        $this->travelTo(routineDay(97));
        runTrialRoutine();
        $this->travelTo(routineDay(100));
        $this->artisan('clinic:convert-trial', ['document' => $clinic->document, '--plan' => 'profissional', '--indefinite' => true])->assertSuccessful();
        $before = routineFootprint($clinic->id, $data);

        $this->travelTo(routineDay(104));
        runTrialRoutine();

        expect($clinic->fresh()->access_status)->toBe(ClinicAccessStatus::Active)
            ->and(routineFootprint($clinic->id, $data))->toBe($before);
        foreach ($data['files'] as $path) {
            Storage::disk(config('clinical.disk'))->assertExists($path);
        }
    });

    it('não elimina a clínica que já teve assinatura, mesmo encerrada, e termina a rotina sem falha', function (): void {
        $clinic = clinicDueForPurge();
        routineStaff($clinic, 'owner');
        ClinicSubscription::factory()->ended()->create(['clinic_id' => $clinic->id]);

        runTrialRoutine();

        expect(Clinic::query()->whereKey($clinic->id)->exists())->toBeTrue()
            ->and(ClinicSubscription::query()->where('clinic_id', $clinic->id)->exists())->toBeTrue();
    });

    it('segue eliminando as outras clínicas quando uma falha e termina com falha', function (): void {
        $failing = clinicDueForPurge();
        $other = clinicDueForPurge();
        routineStaff($failing, 'owner');
        routineStaff($other, 'owner');

        app()->bind(ClinicPurgeRepositoryInterface::class, fn () => new class($failing->id) extends ClinicPurgeRepository
        {
            // Falha só depois de apagar as linhas, como um erro no meio da transação; não reproduz queda de conexão.
            public function __construct(private readonly string $failingClinicId) {}

            public function purge(string $clinicId): array
            {
                $counts = parent::purge($clinicId);

                if ($clinicId === $this->failingClinicId) {
                    throw new RuntimeException('falha ao eliminar');
                }

                return $counts;
            }
        });

        $this->artisan('clinic:process-trials')->assertFailed();

        expect(Clinic::withTrashed()->whereKey($other->id)->exists())->toBeFalse()
            ->and(Clinic::query()->whereKey($failing->id)->exists())->toBeTrue()
            ->and(User::query()->where('clinic_id', $failing->id)->count())->toBe(1);
    });
});

it('segue com a rotina do dia e termina com falha atribuída aos arquivos pendentes quando só a nova tentativa deles falha', function (): void {
    $clinic = Clinic::factory()->create([
        'access_status' => ClinicAccessStatus::Trial,
        'trial_ends_at' => now()->subMinute(),
    ]);
    app()->bind(PendingFileDeletionRepositoryInterface::class, fn () => new class extends PendingFileDeletionRepository
    {
        // Falha na leitura das pendências, como o banco recusando a consulta; não reproduz a falha no meio do lote.
        public function nextBatch(int $limit): Collection
        {
            throw new RuntimeException('consulta recusada');
        }
    });

    $this->artisan('clinic:process-trials')
        ->expectsOutputToContain('arquivos pendentes')
        ->doesntExpectOutputToContain('0 clínica(s)')
        ->assertFailed();

    expect($clinic->fresh()->access_status)->toBe(ClinicAccessStatus::TrialExpired);
});

it('agenda a rotina do teste gratuito para todo dia às 4h', function (): void {
    $events = collect(app(Schedule::class)->events())
        ->filter(fn (Event $event): bool => str_contains((string) $event->command, 'clinic:process-trials'));

    expect($events)->toHaveCount(1)
        ->and($events->first()->expression)->toBe('0 4 * * *');
});

describe('lembretes do fim do teste', function (): void {
    it('lembra os owners 4 dias e 1 dia antes do fim contados no fuso da clínica, avisa no vencimento com a data da eliminação e o plano indicado na hora, uma vez cada, e não lembra a clínica que já assinou', function (): void {
        $endsAt = CarbonImmutable::parse('2027-01-18 01:30:00', 'UTC');
        $clinic = Clinic::factory()->trial()->create(['timezone' => 'America/Sao_Paulo', 'trial_ends_at' => $endsAt]);
        $owners = [routineStaff($clinic, 'owner'), routineStaff($clinic, 'owner')];
        $admin = routineStaff($clinic, 'admin');
        $converted = Clinic::factory()->trial()->create(['timezone' => 'America/Sao_Paulo', 'trial_ends_at' => $endsAt]);
        $convertedOwner = routineStaff($converted, 'owner');
        app(ClinicTrialService::class)->convert($converted->document, new ManualSubscriptionGrant(PlanCode::Profissional, null, null));

        $steps = [
            ['2027-01-12 07:00:00', []],
            ['2027-01-13 07:00:00', ['TrialEndingNotification' => 1]],
            ['2027-01-13 20:00:00', ['TrialEndingNotification' => 1]],
            ['2027-01-16 07:00:00', ['TrialEndingNotification' => 2]],
            ['2027-01-17 07:00:00', ['TrialEndingNotification' => 2]],
            ['2027-01-18 07:00:00', ['TrialEndedNotification' => 1, 'TrialEndingNotification' => 2]],
            ['2027-01-18 20:00:00', ['TrialEndedNotification' => 1, 'TrialEndingNotification' => 2]],
        ];

        foreach ($steps as [$instant, $expected]) {
            if ($instant === '2027-01-16 07:00:00') {
                routineStaff($clinic, 'client');
            }

            $this->travelTo(CarbonImmutable::parse($instant, 'UTC'));
            runTrialRoutine();

            foreach ($owners as $owner) {
                expect(clinicNoticesSentTo($owner))->toBe($expected, "aos owners em {$instant}");
            }
        }

        $texts = Notification::sent($owners[0], TrialEndingNotification::class)->map(fn (TrialEndingNotification $notification): string => clinicNoticeText($notification))->all();
        $ended = clinicNoticeText(Notification::sent($owners[0], TrialEndedNotification::class)->sole());

        expect($texts[0])->toContain('termina em 4 dias')->toContain('termina em 17/01/2027')->toContain('o plano indicado é o Essencial')
            ->and($texts[1])->toContain('termina amanhã')->toContain('o plano indicado é o Profissional')
            ->and($ended)->toContain('terminou')->toContain('eliminados de forma definitiva em 17/04/2027')->toContain('o plano indicado é o Profissional')
            ->and(clinicNoticesSentTo($admin))->toBe([])
            ->and(clinicNoticesSentTo($convertedOwner))->toBe([]);
    });
});
