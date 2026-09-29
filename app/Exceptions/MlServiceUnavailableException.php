<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/**
 * Carrega só a rota do serviço de ML e o status recebido: nunca a requisição, que leva o token.
 */
class MlServiceUnavailableException extends RuntimeException
{
    private function __construct(
        string $reason,
        public readonly string $route,
        public readonly ?int $status = null,
    ) {
        parent::__construct("Serviço de ML indisponível em {$route}: {$reason}.");
    }

    public static function notConfigured(string $route): self
    {
        return new self('url ou token não configurados', $route);
    }

    public static function unreachable(string $route): self
    {
        return new self('sem resposta dentro do tempo limite', $route);
    }

    public static function respondedWith(int $status, string $route): self
    {
        return new self("respondeu {$status}", $route, $status);
    }

    public static function malformedBody(string $route): self
    {
        return new self('corpo fora do contrato', $route, 200);
    }

    /**
     * @return array{route: string, status: int|null}
     */
    public function context(): array
    {
        return ['route' => $this->route, 'status' => $this->status];
    }
}
