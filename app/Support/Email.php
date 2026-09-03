<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Utilitários para normalização de e-mail, no mesmo espírito do `Cpf`.
 */
class Email
{
    /**
     * Forma canônica do endereço: sem espaço nas pontas e em minúsculas.
     *
     * A parte local é sensível a caixa pela RFC, e nenhum provedor relevante a
     * trata assim. Canonizar é o que permite comparar por igualdade — e usar o
     * índice único da coluna — em vez de espalhar busca insensível a caixa.
     */
    public static function normalize(string $email): string
    {
        return mb_strtolower(trim($email));
    }

    public static function fingerprint(string $email): string
    {
        return hash_hmac('sha256', self::normalize($email), (string) config('app.key'));
    }
}
