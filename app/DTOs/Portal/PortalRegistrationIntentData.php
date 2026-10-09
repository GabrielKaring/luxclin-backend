<?php

declare(strict_types=1);

namespace App\DTOs\Portal;

use Carbon\CarbonInterface;

/**
 * Dados de uma intenção de autocadastro do portal prontos para persistir.
 *
 * O `token` viaja em claro até o repositório, que é quem o guarda como hash.
 */
readonly class PortalRegistrationIntentData
{
    public function __construct(
        public string $clinicId,
        public string $name,
        public string $email,
        public string $cpf,
        public ?string $phone,
        public string $token,
        public CarbonInterface $expiresAt,
    ) {}
}
