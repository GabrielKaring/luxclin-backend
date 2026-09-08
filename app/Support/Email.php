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

    /**
     * Domínio do endereço, em minúsculas, ou nulo quando não há exatamente uma
     * arroba com texto dos dois lados.
     *
     * Nulo é para o chamador seguir sem opinar: a forma do endereço é
     * responsabilidade da regra `email` do framework, e duplicar essa checagem
     * aqui só produziria duas mensagens diferentes para o mesmo defeito.
     */
    public static function domain(string $email): ?string
    {
        $parts = explode('@', self::normalize($email));

        if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') {
            return null;
        }

        return $parts[1];
    }

    public static function fingerprint(string $email): string
    {
        return hash_hmac('sha256', self::normalize($email), (string) config('app.key'));
    }
}
