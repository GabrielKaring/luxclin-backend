<?php

declare(strict_types=1);

namespace App\Support;

use InvalidArgumentException;

/**
 * Chaves do repertório de procedimentos no vetor de features.
 *
 * O conjunto é aberto e esparso: existe uma chave por procedimento que a
 * cliente **de fato realizou**, e não uma por procedimento do catálogo. Quem
 * recomenda parte do catálogo da clínica para saber o que falta; carregar o
 * catálogo inteiro no vetor encheria de nulos o que a medida de completude
 * usa para detectar materialização quebrada.
 */
final class ProcedureFeatureKey
{
    private const PREFIX = 'procedure';

    /**
     * Quantas vezes a cliente realizou o procedimento até a data de corte.
     */
    public static function count(string $procedureId): string
    {
        return self::prefixed($procedureId).'_count_lifetime';
    }

    /**
     * Dias entre a última vez que a cliente realizou o procedimento e a data
     * de corte.
     */
    public static function daysSinceLast(string $procedureId): string
    {
        return self::prefixed($procedureId).'_days_since_last';
    }

    /**
     * Identificador vazio geraria uma chave-fantasma (`procedure__count...`)
     * que o serviço de ML receberia como feature legítima.
     */
    private static function prefixed(string $procedureId): string
    {
        if (trim($procedureId) === '') {
            throw new InvalidArgumentException('Procedimento sem identificador não vira chave de feature.');
        }

        return self::PREFIX.'_'.$procedureId;
    }
}
