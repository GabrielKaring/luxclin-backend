<?php

declare(strict_types=1);

namespace App\Services\Clinic;

use App\Repositories\Contracts\ClinicPurgeRepositoryInterface;
use App\Repositories\Contracts\ClinicRepositoryInterface;
use App\Repositories\Contracts\TrialAuditRepositoryInterface;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\PermissionRegistrar;
use Throwable;

class ClinicPurgeService
{
    public function __construct(
        private readonly ClinicRepositoryInterface $clinics,
        private readonly ClinicPurgeRepositoryInterface $purge,
        private readonly TrialAuditRepositoryInterface $audit,
        private readonly ClinicTrialService $trials,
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
            $counts = [...$this->purge->purge($clinicId), 'files' => count($files)];

            $this->audit->recordPurge($clinic, $counts);

            return ['files' => $files, 'counts' => $counts];
        });

        if ($purged === null) {
            return false;
        }

        Log::info('Clínica com teste vencido eliminada.', ['clinic_id' => $clinicId, 'counts' => $purged['counts']]);

        $this->registrar->forgetCachedPermissions();
        $this->deleteFiles($clinicId, $purged['files']);

        return true;
    }

    /**
     * O banco já foi apagado: falha no storage não desfaz nada, só deixa o rastro dos órfãos.
     *
     * @param  list<array{disk: string, path: string}>  $files
     */
    private function deleteFiles(string $clinicId, array $files): void
    {
        foreach (collect($files)->groupBy('disk') as $disk => $entries) {
            $paths = $entries->pluck('path')->all();
            $failure = null;

            try {
                $deleted = Storage::disk($disk)->delete($paths);
            } catch (Throwable $e) {
                $deleted = false;
                $failure = $e;
            }

            if (! $deleted) {
                Log::error('Arquivos da clínica eliminada não foram apagados do storage.', array_filter([
                    'clinic_id' => $clinicId,
                    'disk' => $disk,
                    'paths' => $paths,
                    'exception' => $failure,
                ]));
            }
        }
    }
}
