<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Repositories\Contracts\ClinicRepositoryInterface;
use App\Services\Clinic\ClinicAccess;
use App\Services\Clinic\ClinicTrialService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureClinicWritable
{
    public function __construct(
        private readonly ClinicRepositoryInterface $clinics,
        private readonly ClinicTrialService $trial,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $clinicId = $request->user()?->clinic_id;
        $access = $request->isMethodSafe() || $clinicId === null ? null : $this->accessOf($clinicId);

        if ($access === null || $access->status->allowsWrites()) {
            return $next($request);
        }

        return response()->json([
            'error' => true,
            'code' => 'TRIAL_EXPIRED',
            'message' => 'O período de teste terminou. Seus dados seguem disponíveis para consulta e exportação.',
            'deletion_at' => $access->deletionAt?->toISOString(),
        ], 403);
    }

    private function accessOf(string $clinicId): ?ClinicAccess
    {
        $clinic = $this->clinics->find($clinicId);

        return $clinic === null ? null : $this->trial->accessOf($clinic);
    }
}
