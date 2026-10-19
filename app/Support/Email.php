<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Utilitários para normalização de e-mail, no mesmo espírito do `Cpf`.
 */
class Email
{
    /**
     * Domínios de topo reservados pela RFC 2606 e pela RFC 6761: não existem na
     * raiz do DNS, então nenhum endereço abaixo deles chega a uma caixa.
     */
    private const RESERVED_TLDS = ['test', 'example', 'invalid', 'local', 'localhost'];

    /**
     * Segundos níveis reservados pela RFC 2606 para documentação.
     */
    private const RESERVED_DOMAINS = ['example.com', 'example.net', 'example.org'];

    public static function normalize(string $email): string
    {
        return mb_strtolower(trim($email));
    }

    /**
     * Domínio do endereço, em minúsculas, ou nulo quando não há exatamente uma
     * arroba com texto dos dois lados.
     */
    public static function domain(string $email): ?string
    {
        $parts = explode('@', self::normalize($email));

        if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') {
            return null;
        }

        return $parts[1];
    }

    /**
     * Vale para o domínio e para qualquer subdomínio dele: `ana@luxclin.test`
     * e `a@sub.example.com` são igualmente inalcançáveis.
     */
    public static function isReservedDomain(string $domain): bool
    {
        $domain = rtrim(mb_strtolower(trim($domain)), '.');

        if ($domain === '') {
            return false;
        }

        $labels = explode('.', $domain);

        if (in_array(end($labels), self::RESERVED_TLDS, true)) {
            return true;
        }

        $matches = array_filter(
            self::RESERVED_DOMAINS,
            static fn (string $reserved): bool => $domain === $reserved || str_ends_with($domain, '.'.$reserved),
        );

        return $matches !== [];
    }

    public static function fingerprint(string $email): string
    {
        return hash_hmac('sha256', self::normalize($email), (string) config('app.key'));
    }
}
