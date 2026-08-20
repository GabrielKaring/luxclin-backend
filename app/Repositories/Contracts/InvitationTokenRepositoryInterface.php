<?php

declare(strict_types=1);

namespace App\Repositories\Contracts;

use App\Enums\InvitationContext;
use Carbon\CarbonInterface;

interface InvitationTokenRepositoryInterface
{
    /**
     * Guarda o convite. Recebe o token em claro e guarda só o resumo dele — o
     * formato do hash é assunto do repositório, e de mais ninguém.
     */
    public function store(string $userId, InvitationContext $context, string $token, CarbonInterface $expiresAt): void;

    public function discardPending(string $userId, InvitationContext $context): void;

    public function findPendingUserId(string $token, InvitationContext $context): ?string;

    public function consume(string $token, InvitationContext $context): ?string;

    /**
     * Momento da última emissão para aquele usuário e contexto, usada ou não. É o que
     * sustenta o intervalo mínimo entre solicitações: contar só as pendentes deixaria
     * quem consome o token pedir outro em seguida.
     */
    public function lastIssuedAt(string $userId, InvitationContext $context): ?CarbonInterface;
}
