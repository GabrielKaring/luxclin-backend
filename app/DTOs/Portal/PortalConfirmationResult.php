<?php

declare(strict_types=1);

namespace App\DTOs\Portal;

use App\Models\User;

/**
 * Desfecho da confirmação do cadastro do portal: a sessão da conta criada, ou
 * o pedido de vínculo à espera da clínica, que não abre sessão.
 */
final readonly class PortalConfirmationResult
{
    /**
     * @param  array<string, mixed>  $tokens
     */
    private function __construct(
        public ?User $user,
        public array $tokens,
    ) {}

    /**
     * @param  array<string, mixed>  $tokens
     */
    public static function session(User $user, array $tokens): self
    {
        return new self($user, $tokens);
    }

    public static function pendingApproval(): self
    {
        return new self(null, []);
    }

    public function awaitsApproval(): bool
    {
        return $this->user === null;
    }
}
