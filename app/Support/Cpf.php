<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Utilitários para normalização e validação de CPF.
 */
class Cpf
{
    /**
     * Remove máscara e retorna apenas os dígitos do CPF.
     */
    public static function digits(?string $cpf): string
    {
        return preg_replace('/\D/', '', (string) $cpf) ?? '';
    }

    /**
     * Aplica a máscara visual 000.000.000-00 ao CPF.
     */
    public static function format(?string $cpf): ?string
    {
        $digits = self::digits($cpf);

        if (strlen($digits) !== 11) {
            return $cpf;
        }

        return substr($digits, 0, 3).'.'.substr($digits, 3, 3).'.'.substr($digits, 6, 3).'-'.substr($digits, 9, 2);
    }

    /**
     * Oculta parte do CPF para perfis sem acesso a dados sensíveis (***.000.000-**).
     */
    public static function partial(?string $cpf): ?string
    {
        $digits = self::digits($cpf);

        if (strlen($digits) !== 11) {
            return null;
        }

        return '***.'.substr($digits, 3, 3).'.'.substr($digits, 6, 3).'-**';
    }

    /**
     * Verifica os dígitos verificadores de um CPF (já sem máscara).
     */
    public static function isValid(?string $cpf): bool
    {
        $cpf = self::digits($cpf);

        if (strlen($cpf) !== 11 || preg_match('/^(\d)\1{10}$/', $cpf)) {
            return false;
        }

        foreach ([9, 10] as $position) {
            $sum = 0;

            for ($i = 0; $i < $position; $i++) {
                $sum += (int) $cpf[$i] * (($position + 1) - $i);
            }

            $digit = (($sum * 10) % 11) % 10;

            if ($digit !== (int) $cpf[$position]) {
                return false;
            }
        }

        return true;
    }
}
