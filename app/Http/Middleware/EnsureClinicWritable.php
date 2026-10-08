<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Repositories\Contracts\ClinicRepositoryInterface;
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

        if ($request->isMethodSafe() || $clinicId === null) {
            return $next($request);
        }

        $clinic = $this->clinics->find($clinicId);

        if ($clinic === null) {
            return $next($request);
        }

        $access = $this->trial->accessOf($clinic);

        if ($access->status->allowsWrites()) {
            return $next($request);
        }

        return response()->json([
            'error' => true,
            'code' => 'TRIAL_EXPIRED',
            'message' => 'O período de teste terminou. Seus dados seguem disponíveis para consulta e exportação.',
            'deletion_at' => $access->deletionAt?->toISOString(),
        ], 403);
    }
}
