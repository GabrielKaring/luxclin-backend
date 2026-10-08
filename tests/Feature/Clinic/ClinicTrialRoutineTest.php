<?php

declare(strict_types=1);

use App\Enums\ClinicAccessStatus;
use App\Models\Appointment;
use App\Models\ClientDocument;
use App\Models\Clinic;
use App\Models\ClinicalRecord;
use App\Models\ClinicalRecordPhoto;
use App\Models\Commission;
use App\Models\Equipment;
use App\Models\Procedure;
use App\Models\ProfessionalAbsence;
use App\Models\UndeliverableAddress;
use App\Models\User;
use App\Notifications\TrialDeletionWarningNotification;
use App\Repositories\Contracts\ClinicPurgeRepositoryInterface;
use App\Repositories\Eloquent\ClinicPurgeRepository;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
    $record->delete();

    $files = [$photo->path, $photo->thumbnail_path, $document->path];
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
});

describe('aviso de eliminação', function (): void {
    it('avisa só o owner, sete dias antes da eliminação e uma única vez, com a data da eliminação', function (): void {
        $clinic = Clinic::factory()->trial()->create();
        $owner = routineStaff($clinic, 'owner');
        $professional = routineStaff($clinic, 'professional');

        $this->travelTo(routineDay(97)->subMinute());
        runTrialRoutine();
        Notification::assertNothingSent();
        expect($clinic->fresh()->trial_deletion_warned_at)->toBeNull();

        $this->travelTo(routineDay(97));
        runTrialRoutine();
        runTrialRoutine();

        Notification::assertSentToTimes($owner, TrialDeletionWarningNotification::class, 1);
        Notification::assertNotSentTo($professional, TrialDeletionWarningNotification::class);
        Notification::assertSentTo(
            $owner,
            TrialDeletionWarningNotification::class,
            fn (TrialDeletionWarningNotification $notification): bool => str_contains($notification->toMail()->subject, '18/04/2027'),
        );
        expect($clinic->fresh()->trial_deletion_warned_at->equalTo(routineDay(97)))->toBeTrue()
            ->and(routineTrialLog($clinic, 'deletion_warned'))->toBe(1);
    });

    it('não avisa nem elimina a clínica sem owner', function (): void {
        $clinic = Clinic::factory()->trial()->create();
        routineStaff($clinic, 'professional');

        $this->travelTo(routineDay(97));
        runTrialRoutine();
        $this->travelTo(routineDay(300));
        runTrialRoutine();

        Notification::assertNothingSent();
        expect($clinic->fresh())->not->toBeNull()
            ->and($clinic->fresh()->trial_deletion_warned_at)->toBeNull();
    });

    it('não marca como avisada nem elimina a clínica cujo owner tem o e-mail bloqueado', function (): void {
        $clinic = Clinic::factory()->trial()->create();
        $owner = routineStaff($clinic, 'owner');
        UndeliverableAddress::factory()->create(['address' => $owner->email]);

        $this->travelTo(routineDay(97));
        $this->artisan('clinic:process-trials')
            ->expectsOutputToContain('aviso não entregue')
            ->assertSuccessful();
        $this->travelTo(routineDay(120));
        runTrialRoutine();

        Notification::assertNothingSent();
        expect(Clinic::query()->whereKey($clinic->id)->exists())->toBeTrue()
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
                'users', 'appointments', 'appointment_equipment', 'clinical_record_photos', 'client_documents',
                'commissions', 'roles', 'model_has_roles', 'oauth_access_tokens', 'oauth_refresh_tokens',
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

    it('não elimina a clínica convertida depois do aviso e mantém todos os dados', function (): void {
        $clinic = Clinic::factory()->trial()->create();
        $data = populateClinicForPurge($clinic);

        $this->travelTo(routineDay(97));
        runTrialRoutine();
        $this->travelTo(routineDay(100));
        $this->artisan('clinic:convert-trial', ['document' => $clinic->document])->assertSuccessful();
        $before = routineFootprint($clinic->id, $data);

        $this->travelTo(routineDay(104));
        runTrialRoutine();

        expect($clinic->fresh()->access_status)->toBe(ClinicAccessStatus::Active)
            ->and(routineFootprint($clinic->id, $data))->toBe($before);
        foreach ($data['files'] as $path) {
            Storage::disk(config('clinical.disk'))->assertExists($path);
        }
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

it('agenda a rotina do teste gratuito para todo dia às 4h', function (): void {
    $events = collect(app(Schedule::class)->events())
        ->filter(fn (Event $event): bool => str_contains((string) $event->command, 'clinic:process-trials'));

    expect($events)->toHaveCount(1)
        ->and($events->first()->expression)->toBe('0 4 * * *');
});
