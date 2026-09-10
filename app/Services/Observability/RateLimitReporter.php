<?php

declare(strict_types=1);

namespace App\Services\Observability;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

/**
 * Ponto único que torna o estouro de teto observável.
 *
 * Sem esse sinal ninguém descobre que o limite está barrando uso legítimo — só a
 * recepcionista descobre, e ela não tem a quem contar. É ele que permite recalibrar
 * os tetos de `auth.route_throttle` e `auth.credential_throttle` com dado real.
 */
class RateLimitReporter
{
    private const CHANNEL = 'throttle';

    /**
     * Uma linha por origem e rota a cada janela. Para calibrar teto importa saber que
     * um balde estourou, não quantas vezes: sem a janela, quem faz flood numa rota
     * pública escreveria log na velocidade do ataque e encheria o disco — o observador
     * virando o vetor.
     */
    private const WINDOW_SECONDS = 60;

    public function report(Request $request): void
    {
        try {
            $user = $request->user();
            $route = $request->route()?->uri();

            $key = 'throttle-report:'.($user?->getAuthIdentifier() ?? $request->ip()).':'.$route;

            if (RateLimiter::hit($key, self::WINDOW_SECONDS) > 1) {
                return;
            }

            $this->write($request, $route, $user);
        } catch (Throwable $e) {
            Log::warning('Não foi possível reportar o estouro de teto.', ['exception' => $e]);
        }
    }

    private function write(Request $request, ?string $route, ?Authenticatable $user): void
    {
        Log::channel(self::CHANNEL)->warning('Teto de requisição estourado.', [
            'method' => $request->method(),
            'route' => $route,
            'roles' => $user?->getRoleNames()->all(),
            'clinic_id' => $user?->clinic_id,
        ]);
    }
}
