<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Utilitários para normalização e validação de CNPJ, numérico ou alfanumérico.
 *
 * Desde julho de 2026 as doze primeiras posições do CNPJ podem conter letras (IN RFB 2.229/2024);
 * só os dois dígitos verificadores continuam numéricos. Os CNPJs numéricos já emitidos seguem
 * válidos, então as duas formas convivem — daí `normalize()` preservar letras em vez de descartá-las.
 */
class Cnpj
{
    /**
     * Remove máscara e caixa baixa, preservando letras e dígitos.
     */
    public static function normalize(?string $cnpj): string
    {
        return preg_replace('/[^0-9A-Z]/', '', strtoupper((string) $cnpj)) ?? '';
    }

    /**
     * Aplica a máscara visual 00.000.000/0000-00 ao CNPJ.
     */
    public static function format(?string $cnpj): ?string
    {
        $value = self::normalize($cnpj);

        if (strlen($value) !== 14) {
            return $cnpj;
        }

        return substr($value, 0, 2).'.'.substr($value, 2, 3).'.'.substr($value, 5, 3)
            .'/'.substr($value, 8, 4).'-'.substr($value, 12, 2);
    }

    /**
     * Verifica os dígitos verificadores de um CNPJ.
     */
    public static function isValid(?string $cnpj): bool
    {
        $value = self::normalize($cnpj);

        if (preg_match('/^[0-9A-Z]{12}[0-9]{2}$/', $value) !== 1) {
            return false;
        }

        if (preg_match('/^(.)\1{13}$/', $value) === 1) {
            return false;
        }

        foreach ([12, 13] as $position) {
            $sum = 0;
            $weight = 2;

            for ($i = $position - 1; $i >= 0; $i--) {
                $sum += (ord($value[$i]) - 48) * $weight;
                $weight = $weight === 9 ? 2 : $weight + 1;
            }

            $remainder = $sum % 11;
            $digit = $remainder < 2 ? 0 : 11 - $remainder;

            if ($digit !== (int) $value[$position]) {
                return false;
            }
        }

        return true;
    }
}
