<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Features de nome fixo do vetor servido à análise preditiva. O `value` é a
 * chave exata que trafega no contrato com o serviço de ML, e todo valor é
 * numérico: contagem zero vai como `0.0`, e `null` fica reservado para
 * ausência de base para calcular.
 *
 * A janela de agregação é parte da **definição** da feature, e por isso vive
 * aqui e não em `config/ml.php`: mudar a janela muda o significado da chave
 * sem mudar o nome, que é justamente o que o `feature_version` existe para
 * sinalizar. Janela configurável faria o nome mentir em silêncio.
 *
 * As chaves por procedimento não estão neste enum porque não formam conjunto
 * fechado — dependem do catálogo de cada clínica. Elas são montadas em
 * App\Support\ProcedureFeatureKey.
 */
enum FeatureName: string
{
    /**
     * Faixa etária em anos, pelo limite inferior da década: 30.0 cobre dos 30
     * aos 39. Nula para cliente sem data de nascimento. O valor é a faixa, e
     * não a idade exata, porque idade combinada com clínica e histórico curto
     * reidentifica a paciente.
     */
    case AgeBandYears = 'age_band_years';

    case AppointmentsCountLifetime = 'appointments_count_lifetime';

    case AppointmentsCount365d = 'appointments_count_365d';

    case CompletedAppointmentsCountLifetime = 'completed_appointments_count_lifetime';

    case DaysSinceLastAppointment = 'days_since_last_appointment';

    case AvgDaysBetweenAppointments365d = 'avg_days_between_appointments_365d';

    /**
     * Valor médio do atendimento concluído, em reais, como `appointments.price`
     * persiste. Mudar para centavos é mudança de definição e pede
     * `feature_version` novo.
     */
    case AvgTicket365d = 'avg_ticket_365d';

    /**
     * Soma dos atendimentos concluídos na janela, em reais.
     */
    case Revenue365d = 'revenue_365d';

    case DistinctProceduresLifetime = 'distinct_procedures_lifetime';

    /**
     * Dias de histórico que a feature recorta a partir da `feature_date`.
     * `null` é não recortar: o histórico inteiro do cliente naquela clínica
     * para as features de contagem, e nenhum histórico para as de perfil, que
     * descrevem a cliente e não o que ela fez.
     */
    public function windowDays(): ?int
    {
        return match ($this) {
            self::AppointmentsCount365d,
            self::AvgDaysBetweenAppointments365d,
            self::AvgTicket365d,
            self::Revenue365d => 365,

            self::AgeBandYears,
            self::AppointmentsCountLifetime,
            self::CompletedAppointmentsCountLifetime,
            self::DaysSinceLastAppointment,
            self::DistinctProceduresLifetime => null,
        };
    }

    /**
     * Nomes de todas as features de nome fixo, na ordem de declaração. É o
     * denominador da completude: o vetor de um cliente tem essas chaves
     * sempre, preenchidas ou nulas.
     *
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
