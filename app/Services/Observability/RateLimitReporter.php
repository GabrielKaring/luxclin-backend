<?php

declare(strict_types=1);

namespace App\Services\Observability;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Ponto único que torna o estouro de teto observável.
 *
 * Sem esse sinal ninguém descobre que o limite está barrando uso legítimo — só a
 * recepcionista descobre, e ela não tem a quem contar. É ele que permite recalibrar
 * os tetos de `auth.route_throttle` com dado real depois do go-live.
 */
class RateLimitReporter
{
    private const CHANNEL = 'throttle';

    public function report(Request $request): void
    {
        $user = $request->user();

        if ($user === null) {
            return;
        }

        try {
            Log::channel(self::CHANNEL)->warning('Teto de requisição estourado.', [
                'method' => $request->method(),
                'route' => $request->route()?->uri(),
                'roles' => $user->getRoleNames()->all(),
                'clinic_id' => $user->clinic_id,
            ]);
        } catch (Throwable $e) {
            Log::warning('Não foi possível reportar o estouro de teto.', ['exception' => $e]);
        }
    }
}
