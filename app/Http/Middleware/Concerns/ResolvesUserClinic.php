<?php

declare(strict_types=1);

namespace App\Http\Middleware\Concerns;

use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

trait ResolvesUserClinic
{
    /**
     * Sem usuário a requisição segue sem clínica; usuário autenticado sem clínica é recusado, como no HasTenantScope.
     */
    private function clinicIdOf(Request $request): ?string
    {
        $user = $request->user();

        if ($user === null) {
            return null;
        }

        if ($user->clinic_id === null) {
            throw new AccessDeniedHttpException;
        }

        return $user->clinic_id;
    }
}
