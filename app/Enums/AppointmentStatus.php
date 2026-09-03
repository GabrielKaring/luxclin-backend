<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Ciclo de vida do agendamento. Os valores são os mesmos persistidos na coluna
 * `appointments.status` e cobertos pela CHECK constraint do banco.
 */
enum AppointmentStatus: string
{
    case Pending = 'pending';

    case Confirmed = 'confirmed';

    case InProgress = 'in_progress';

    case Completed = 'completed';

    case Cancelled = 'cancelled';

    case NoShow = 'no_show';

    /**
     * O agendamento ainda está em aberto: não começou nem foi encerrado, então
     * aceita edição. Cancelamento e check-in têm regra própria.
     */
    public function isOpen(): bool
    {
        return match ($this) {
            self::Pending, self::Confirmed => true,
            self::InProgress, self::Completed, self::Cancelled, self::NoShow => false,
        };
    }

    /**
     * A confirmação só faz sentido enquanto o agendamento aguarda resposta do
     * cliente — depois disso o estado já avançou ou foi encerrado.
     */
    public function isConfirmable(): bool
    {
        return match ($this) {
            self::Pending => true,
            self::Confirmed, self::InProgress, self::Completed, self::Cancelled, self::NoShow => false,
        };
    }

    /**
     * Cancelar devolve o horário para a agenda, o que só faz sentido enquanto o
     * atendimento não começou nem foi encerrado.
     */
    public function isCancellable(): bool
    {
        return match ($this) {
            self::Pending, self::Confirmed => true,
            self::InProgress, self::Completed, self::Cancelled, self::NoShow => false,
        };
    }

    /**
     * O check-in só faz sentido no agendamento ainda marcado, tenha o cliente
     * confirmado presença ou não.
     */
    public function isCheckInable(): bool
    {
        return match ($this) {
            self::Pending, self::Confirmed => true,
            self::InProgress, self::Completed, self::Cancelled, self::NoShow => false,
        };
    }

    /**
     * A falta só faz sentido no agendamento que continuava de pé à espera do
     * cliente. O que já começou tem check-in, e o que foi encerrado — concluído,
     * cancelado ou já marcado como falta — não volta atrás.
     *
     * É exatamente o conjunto em aberto, então a regra é derivada em vez de
     * repetida: se um estado novo passar a contar como em aberto, a falta o
     * acompanha. No dia em que as duas divergirem, este método volta a ter
     * `match` próprio.
     */
    public function isMissable(): bool
    {
        return $this->isOpen();
    }

    /**
     * O atendimento ainda espera acontecer: não foi executado nem descartado.
     * Mais largo que isOpen(), porque o que já está em andamento também ainda
     * não terminou.
     */
    public function awaitsExecution(): bool
    {
        return match ($this) {
            self::Pending, self::Confirmed, self::InProgress => true,
            self::Completed, self::Cancelled, self::NoShow => false,
        };
    }

    /**
     * O prontuário só pode ser aberto depois que o atendimento começou.
     */
    public function allowsClinicalRecord(): bool
    {
        return match ($this) {
            self::InProgress, self::Completed => true,
            self::Pending, self::Confirmed, self::Cancelled, self::NoShow => false,
        };
    }

    /**
     * O agendamento reserva profissional, sala e equipamento na agenda —
     * cancelamento e falta liberam o horário para outra reserva.
     */
    public function occupiesAgenda(): bool
    {
        return match ($this) {
            self::Pending, self::Confirmed, self::InProgress, self::Completed => true,
            self::Cancelled, self::NoShow => false,
        };
    }

    /**
     * Valores que liberam o horário, para excluir das consultas de agenda.
     *
     * @return list<string>
     */
    public static function valuesFreeingAgenda(): array
    {
        return array_column(
            array_filter(self::cases(), fn (self $status): bool => ! $status->occupiesAgenda()),
            'value',
        );
    }

    /**
     * Valores ainda em aberto, para restringir consultas aos agendamentos que
     * uma mudança de agenda ainda alcança — o que já começou ou terminou é
     * histórico e não se mexe.
     *
     * @return list<string>
     */
    public static function valuesStillOpen(): array
    {
        return array_column(
            array_filter(self::cases(), fn (self $status): bool => $status->isOpen()),
            'value',
        );
    }

    /**
     * Valores do que ainda espera acontecer, para restringir consultas ao que
     * está pela frente.
     *
     * @return list<string>
     */
    public static function valuesAwaitingExecution(): array
    {
        return array_column(
            array_filter(self::cases(), fn (self $status): bool => $status->awaitsExecution()),
            'value',
        );
    }

    /**
     * Todos os valores aceitos, para regras de validação.
     *
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }

    /**
     * Contagem parcial vinda do banco completada com todos os status. Painel que
     * omite o status sem ocorrência faz o card desaparecer da tela em vez de
     * mostrar zero.
     *
     * @param  array<string, int>  $counts
     * @return array<string, int>
     */
    public static function countsForAll(array $counts): array
    {
        $filled = [];

        foreach (self::values() as $status) {
            $filled[$status] = $counts[$status] ?? 0;
        }

        return $filled;
    }
}
