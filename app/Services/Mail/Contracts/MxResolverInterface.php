<?php

declare(strict_types=1);

namespace App\Services\Mail\Contracts;

/**
 * Consulta se um domínio publica servidor de e-mail.
 *
 * Existe como interface por dois motivos. O primeiro é o teste: a suíte não
 * pode depender de DNS real, senão passa a falhar por rede alheia e a medir o
 * mundo em vez do código. O segundo é a honestidade do retorno — ver abaixo.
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
     *
     * Um booleano só forçaria a tratar "não sei" como "não tem", e aí
     * instabilidade de rede viraria convite recusado. Quem chama decide, e a
     * decisão deste projeto é aceitar no `null`.
     */
    public function hasMailExchanger(string $domain): ?bool;
}
