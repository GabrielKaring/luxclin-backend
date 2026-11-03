<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\Models\Appointment;
use App\Models\ClientAlert;
use App\Models\ClientDocument;
use App\Models\ClientExport;
use App\Models\ClientImport;
use App\Models\ClientNote;
use App\Models\Clinic;
use App\Models\ClinicalRecord;
use App\Models\ClinicalRecordAddendum;
use App\Models\ClinicalRecordPhoto;
use App\Models\Commission;
use App\Models\DataSubjectRequest;
use App\Models\Equipment;
use App\Models\MaintenanceWindow;
use App\Models\Procedure;
use App\Models\ProfessionalAbsence;
use App\Models\ProfessionalProfile;
use App\Models\Room;
use App\Models\User;
use App\Repositories\Contracts\ClinicPurgeRepositoryInterface;
use App\Support\ClientExportPath;
use App\Support\ClientImportPath;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Passport;
use Spatie\Activitylog\Models\Activity;

class ClinicPurgeRepository implements ClinicPurgeRepositoryInterface
{
    /**
     * Models com `clinic_id` que gravam histórico próprio no activity_log.
     *
     * @var list<class-string<Model>>
     */
    private const LOGGED_CLINIC_MODELS = [
        Appointment::class,
        ClientAlert::class,
        ClientDocument::class,
        ClientNote::class,
        ClinicalRecord::class,
        ClinicalRecordAddendum::class,
        ClinicalRecordPhoto::class,
        Commission::class,
        DataSubjectRequest::class,
        Equipment::class,
        MaintenanceWindow::class,
        Procedure::class,
        ProfessionalAbsence::class,
        ProfessionalProfile::class,
        Room::class,
    ];

    public function storedFiles(string $clinicId): array
    {
        $photos = DB::table((new ClinicalRecordPhoto)->getTable())
            ->where('clinic_id', $clinicId)
            ->get(['disk', 'path', 'thumbnail_path'])
            ->flatMap(fn (object $photo): array => array_map(
                fn (string $path): array => ['disk' => $photo->disk, 'path' => $path],
                array_values(array_filter([$photo->path, $photo->thumbnail_path])),
            ));

        $documents = DB::table((new ClientDocument)->getTable())
            ->where('clinic_id', $clinicId)
            ->get(['disk', 'path'])
            ->map(fn (object $document): array => ['disk' => $document->disk, 'path' => $document->path]);

        $exports = DB::table((new ClientExport)->getTable())
            ->where('clinic_id', $clinicId)
            ->get(['id', 'disk'])
            ->map(fn (object $export): array => [
                'disk' => $export->disk,
                'path' => ClientExportPath::of($clinicId, $export->id),
            ]);

        $imports = DB::table((new ClientImport)->getTable())
            ->where('clinic_id', $clinicId)
            ->get(['id', 'disk'])
            ->flatMap(fn (object $import): array => [
                ['disk' => $import->disk, 'path' => ClientImportPath::source($clinicId, $import->id)],
                ['disk' => $import->disk, 'path' => ClientImportPath::report($clinicId, $import->id)],
            ]);

        return $photos->concat($documents)->concat($exports)->concat($imports)->values()->all();
    }

    public function purge(string $clinicId): array
    {
        $users = User::withTrashed()->where('clinic_id', $clinicId)->get(['id', 'email']);
        $userIds = $users->pluck('id');

        $this->deleteCredentials($userIds, $users->pluck('email'));
        $activityEntries = $this->deleteActivity($clinicId, $userIds);
        $this->deleteRolesAndPermissions($clinicId, $userIds);

        $clinicalRecords = DB::table((new ClinicalRecord)->getTable())->where('clinic_id', $clinicId)->count();
        $appointments = DB::table((new Appointment)->getTable())->where('clinic_id', $clinicId)->delete();
        $deletedUsers = User::withTrashed()->where('clinic_id', $clinicId)->forceDelete();
        Clinic::withTrashed()->whereKey($clinicId)->forceDelete();

        return [
            'users' => $deletedUsers,
            'appointments' => $appointments,
            'clinical_records' => $clinicalRecords,
            'activity_entries' => $activityEntries,
        ];
    }

    /**
     * @param  Collection<int, string>  $userIds
     * @param  Collection<int, string>  $emails
     */
    private function deleteCredentials(Collection $userIds, Collection $emails): void
    {
        $accessTokenIds = Passport::token()->newQuery()->whereIn('user_id', $userIds)->pluck('id');
        $refreshTokenIds = Passport::refreshToken()->newQuery()->whereIn('access_token_id', $accessTokenIds)->pluck('id');

        DB::table('oauth_refresh_token_rotations')
            ->where(fn ($query) => $query
                ->whereIn('access_token_id', $accessTokenIds)
                ->orWhereIn('refresh_token_id', $refreshTokenIds))
            ->delete();

        Passport::refreshToken()->newQuery()->whereKey($refreshTokenIds)->delete();
        Passport::token()->newQuery()->whereKey($accessTokenIds)->delete();
        Passport::authCode()->newQuery()->whereIn('user_id', $userIds)->delete();
        Passport::deviceCode()->newQuery()->whereIn('user_id', $userIds)->delete();

        DB::table(config('session.table'))->whereIn('user_id', $userIds)->delete();
        DB::table(config('auth.passwords.users.table'))->whereIn('email', $emails)->delete();
    }

    /**
     * @param  Collection<int, string>  $userIds
     */
    private function deleteActivity(string $clinicId, Collection $userIds): int
    {
        $userMorph = (new User)->getMorphClass();

        return Activity::query()
            ->where(function (Builder $query) use ($clinicId, $userIds, $userMorph): void {
                $query
                    ->where(fn (Builder $q): Builder => $q
                        ->where('causer_type', $userMorph)
                        ->whereIn('causer_id', $userIds))
                    ->orWhere(fn (Builder $q): Builder => $q
                        ->where('subject_type', $userMorph)
                        ->whereIn('subject_id', $userIds))
                    ->orWhere(fn (Builder $q): Builder => $q
                        ->where('subject_type', (new Clinic)->getMorphClass())
                        ->where('subject_id', $clinicId));

                foreach (self::LOGGED_CLINIC_MODELS as $model) {
                    $instance = new $model;

                    $query->orWhere(fn (Builder $q): Builder => $q
                        ->where('subject_type', $instance->getMorphClass())
                        ->whereIn('subject_id', DB::table($instance->getTable())
                            ->where('clinic_id', $clinicId)
                            ->select('id')));
                }

                foreach ($this->clinicLinks($clinicId, $userIds) as $key => $values) {
                    foreach (['attributes', 'old'] as $section) {
                        $query->orWhere(fn (Builder $q): Builder => $q
                            ->whereIn("properties->{$section}->{$key}", $values));
                    }
                }
            })
            ->delete();
    }

    /**
     * @param  Collection<int, string>  $userIds
     * @return array<string, list<string>>
     */
    private function clinicLinks(string $clinicId, Collection $userIds): array
    {
        $users = $userIds->values()->all();

        return [
            'clinic_id' => [$clinicId],
            'client_id' => $users,
            'user_id' => $users,
            'clinical_record_id' => DB::table((new ClinicalRecord)->getTable())
                ->where('clinic_id', $clinicId)
                ->pluck('id')
                ->all(),
        ];
    }

    /**
     * @param  Collection<int, string>  $userIds
     */
    private function deleteRolesAndPermissions(string $clinicId, Collection $userIds): void
    {
        $tables = config('permission.table_names');
        $teamKey = config('permission.column_names.team_foreign_key');
        $morphKey = config('permission.column_names.model_morph_key');

        foreach ([$tables['model_has_roles'], $tables['model_has_permissions']] as $table) {
            DB::table($table)
                ->where(fn ($query) => $query
                    ->where($teamKey, $clinicId)
                    ->orWhereIn($morphKey, $userIds))
                ->delete();
        }

        DB::table($tables['roles'])->where($teamKey, $clinicId)->delete();
    }
}
