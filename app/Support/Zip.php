<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Utilitários para normalização de CEP, no mesmo espírito do `Cpf`.
 */
class Zip
{
    /**
     * Remove máscara e retorna apenas os dígitos do CEP.
     */
    public static function digits(?string $zip): string
    {
        return preg_replace('/\D/', '', (string) $zip) ?? '';
    }
}
