<?php

declare(strict_types=1);

namespace App\DTOs\Client;

readonly class ClientImportParsedRow
{
    /**
     * @param  array<string, ?string>  $raw
     * @param  array<string, mixed>  $payload
     * @param  list<ClientImportProblem>  $errors
     */
    public function __construct(
        public array $raw,
        public array $payload,
        public array $errors,
        public bool $isExample,
    ) {}

    public function comparableCpf(): ?string
    {
        return $this->isExample ? null : $this->payload['cpf'];
    }

    public function email(): ?string
    {
        return $this->payload['email'];
    }
}
