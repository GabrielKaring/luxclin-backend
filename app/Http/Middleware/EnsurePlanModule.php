<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Enums\PlanModule;
use App\Exceptions\PlanModuleUnavailableException;
use App\Repositories\Contracts\ClinicRepositoryInterface;
use App\Services\Billing\EntitlementService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsurePlanModule
{
    public function __construct(
        private readonly ClinicRepositoryInterface $clinics,
        private readonly EntitlementService $entitlements,
    ) {}

    public function handle(Request $request, Closure $next, string $module): Response
    {
        $planModule = PlanModule::from($module);
        $clinicId = $request->user()?->clinic_id;

        // Sem clínica não há plano a recomendar: quem decide é a permissão, que nega o módulo pago.
        if ($clinicId === null) {
            return $next($request);
        }

        if (! $this->entitlements->hasModule($this->clinics->find($clinicId), $planModule)) {
            throw new PlanModuleUnavailableException($planModule);
        }

        return $next($request);
    }
}
