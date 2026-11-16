<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Http\Middleware\Concerns\ResolvesUserClinic;
use App\Repositories\Contracts\ClinicRepositoryInterface;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureOnboardingCompleted
{
    use ResolvesUserClinic;

    public function __construct(
        private readonly ClinicRepositoryInterface $clinics,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $clinicId = $this->clinicIdOf($request);

        if ($clinicId === null) {
            return $next($request);
        }

        $clinic = $this->clinics->find($clinicId);

        if ($clinic !== null && ! $clinic->onboarding_step->isCompleted()) {
            return response()->json([
                'error' => true,
                'code' => 'ONBOARDING_INCOMPLETE',
                'message' => 'Conclua o cadastro da clínica para usar o sistema.',
                'onboarding_step' => $clinic->onboarding_step,
            ], 403);
        }

        return $next($request);
    }
}
