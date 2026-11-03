<?php

declare(strict_types=1);

namespace App\Services\Client;

final class ClientImportBatchLookup
{
    /** @var array<string, int> */
    private array $takenCpfs;

    /** @var array<string, int> */
    private array $emailsInUse;

    /**
     * @param  list<string>  $takenCpfs
     * @param  list<string>  $emailsInUse
     * @param  array<string, int>  $firstLines
     * @param  array<string, int>  $firstEmailLines
     */
    public function __construct(array $takenCpfs, array $emailsInUse, private array $firstLines = [], private array $firstEmailLines = [])
    {
        $this->takenCpfs = array_flip($takenCpfs);
        $this->emailsInUse = array_flip($emailsInUse);
    }

    public function isTaken(?string $cpf): bool
    {
        return $cpf !== null && array_key_exists($cpf, $this->takenCpfs);
    }

    public function firstLineOf(?string $cpf): ?int
    {
        return $cpf !== null ? ($this->firstLines[$cpf] ?? null) : null;
    }

    public function remember(?string $cpf, int $line): void
    {
        if ($cpf !== null) {
            $this->firstLines[$cpf] ??= $line;
        }
    }

    public function isEmailInUse(?string $email): bool
    {
        return $email !== null && array_key_exists($email, $this->emailsInUse);
    }

    /**
     * Linha anterior que já reservou o e-mail, ou nulo quando ele fica com esta linha.
     */
    public function claimEmail(string $email, int $line): ?int
    {
        $first = $this->firstEmailLines[$email] ?? null;
        $this->firstEmailLines[$email] ??= $line;

        return $first;
    }
}
