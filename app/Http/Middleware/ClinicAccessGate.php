<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Enums\ClinicAccessStatus;
use App\Repositories\Contracts\ClinicRepositoryInterface;
use App\Services\Clinic\ClinicAccess;
use App\Services\Clinic\ClinicAccessService;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use LogicException;
use Symfony\Component\HttpFoundation\Response;

abstract class ClinicAccessGate
{
    public function __construct(
        private readonly ClinicRepositoryInterface $clinics,
        private readonly ClinicAccessService $access,
    ) {}

    abstract protected function guards(Request $request): bool;

    abstract protected function allows(ClinicAccessStatus $status): bool;

    public function handle(Request $request, Closure $next): Response
    {
        $access = $this->guards($request) ? $this->accessOf($request) : null;

        if ($access === null || $this->allows($access->status)) {
            return $next($request);
        }

        return $this->deny($access);
    }

    // Os dois portões rodam na mesma requisição: o acesso é calculado uma vez só.
    private function accessOf(Request $request): ?ClinicAccess
    {
        if ($request->attributes->has(ClinicAccess::class)) {
            return $request->attributes->get(ClinicAccess::class);
        }

        $clinicId = $request->user()?->clinic_id;
        $clinic = $clinicId === null ? null : $this->clinics->find($clinicId);
        $access = $clinic === null ? null : $this->access->accessOf($clinic);

        $request->attributes->set(ClinicAccess::class, $access);

        return $access;
    }

    private function deny(ClinicAccess $access): JsonResponse
    {
        return response()->json([
            'error' => true,
            'code' => $access->status->denialCode(),
            ...$this->denial($access),
        ], 403);
    }

    private function denial(ClinicAccess $access): array
    {
        return match ($access->status) {
            ClinicAccessStatus::TrialExpired => [
                'message' => 'O período de teste terminou. Seus dados seguem disponíveis para consulta e exportação.',
                'deletion_at' => $access->deletionAt?->toISOString(),
            ],
            ClinicAccessStatus::Suspended => [
                'message' => 'A assinatura da clínica está com o pagamento em atraso. Seus dados seguem disponíveis para consulta e exportação até o bloqueio.',
                'status' => $access->status->value,
                'blocked_at' => $access->blockedAt?->toISOString(),
            ],
            ClinicAccessStatus::Canceled => [
                'message' => 'A assinatura da clínica foi cancelada. Seus dados seguem disponíveis para consulta e exportação até o bloqueio.',
                'status' => $access->status->value,
                'blocked_at' => $access->blockedAt?->toISOString(),
            ],
            ClinicAccessStatus::Blocked => [
                'message' => 'O acesso da clínica está bloqueado por falta de pagamento. Os dados seguem guardados e podem ser exportados.',
                'status' => $access->status->value,
            ],
            ClinicAccessStatus::Trial,
            ClinicAccessStatus::Active,
            ClinicAccessStatus::PastDue => throw new LogicException("O acesso {$access->status->value} não recusa requisição."),
        };
    }
}
