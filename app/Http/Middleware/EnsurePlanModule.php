<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Enums\PlanModule;
use App\Exceptions\PlanModuleUnavailableException;
use App\Http\Middleware\Concerns\ResolvesUserClinic;
use App\Services\Billing\EntitlementService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsurePlanModule
{
    use ResolvesUserClinic;

    public function __construct(
        private readonly EntitlementService $entitlements,
    ) {}

    public function handle(Request $request, Closure $next, string $module): Response
    {
        $planModule = PlanModule::from($module);
        $clinicId = $this->clinicIdOf($request);

        if ($clinicId === null) {
            return $next($request);
        }

        if (! $this->entitlements->hasModuleInClinic($clinicId, $planModule)) {
            throw new PlanModuleUnavailableException($planModule);
        }

        return $next($request);
    }
}
