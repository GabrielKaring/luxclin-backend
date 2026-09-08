<?php

declare(strict_types=1);

namespace App\Services\Mail\Contracts;

/**
 * Consulta se um domínio publica servidor de e-mail.
 */
interface MxResolverInterface
{
    /**
     * Três estados, e a diferença entre os dois últimos é o ponto:
     *
     * - `true`  o domínio publica MX;
     * - `false` a consulta respondeu, e respondeu que não há MX;
     * - `null`  a consulta **não pôde ser concluída** (rede, timeout do
     *           resolvedor, servidor de DNS fora).
     */
    public function hasMailExchanger(string $domain): ?bool;
}
