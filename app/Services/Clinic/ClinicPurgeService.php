<?php

declare(strict_types=1);

namespace App\Services\Clinic;

use App\Repositories\Contracts\ClinicPurgeRepositoryInterface;
use App\Repositories\Contracts\ClinicRepositoryInterface;
use App\Repositories\Contracts\TrialAuditRepositoryInterface;
use App\Services\Storage\PendingFileDeletionService;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Spatie\Permission\PermissionRegistrar;

class ClinicPurgeService
{
    public function __construct(
        private readonly ClinicRepositoryInterface $clinics,
        private readonly ClinicPurgeRepositoryInterface $purge,
        private readonly TrialAuditRepositoryInterface $audit,
        private readonly ClinicTrialService $trials,
        private readonly PendingFileDeletionService $files,
        private readonly PermissionRegistrar $registrar,
    ) {}

    /**
     * @return bool false quando a clínica saiu da janela entre a seleção e o lock
     */
    public function purgeIfDue(string $clinicId, CarbonInterface $now): bool
    {
        $purged = DB::transaction(function () use ($clinicId, $now): ?array {
            $clinic = $this->clinics->findForUpdate($clinicId);

            if ($clinic === null || ! $this->trials->isDueForPurge($clinic, $now)) {
                return null;
            }

            $files = $this->purge->storedFiles($clinicId);
            $counts = $this->purge->purge($clinicId);
            $this->files->schedule($files);

            return ['clinic' => $clinic, 'files' => $files, 'counts' => $counts];
        });

        if ($purged === null) {
            return false;
        }

        $this->registrar->forgetCachedPermissions();

        $deletion = $this->files->deleteScheduled($purged['files'], ['clinic_id' => $clinicId]);
        $counts = [...$purged['counts'], 'files' => $deletion->deleted, 'files_pending' => $deletion->pending];

        $this->audit->recordPurge($purged['clinic'], $counts);

        Log::info('Clínica com teste vencido eliminada.', ['clinic_id' => $clinicId, 'counts' => $counts]);

        return true;
    }
}
