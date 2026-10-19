<?php

declare(strict_types=1);

namespace App\Enums;

enum AppointmentStatus: string
{
    case Pending = 'pending';

    case Confirmed = 'confirmed';

    case InProgress = 'in_progress';

    case Completed = 'completed';

    case Cancelled = 'cancelled';

    case NoShow = 'no_show';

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

    public function isCheckInable(): bool
    {
        return match ($this) {
            self::Pending, self::Confirmed => true,
            self::InProgress, self::Completed, self::Cancelled, self::NoShow => false,
        };
    }

    public function isMissable(): bool
    {
        return $this->isOpen();
    }

    public function awaitsExecution(): bool
    {
        return match ($this) {
            self::Pending, self::Confirmed, self::InProgress => true,
            self::Completed, self::Cancelled, self::NoShow => false,
        };
    }

    public function allowsClinicalRecord(): bool
    {
        return match ($this) {
            self::InProgress, self::Completed => true,
            self::Pending, self::Confirmed, self::Cancelled, self::NoShow => false,
        };
    }

    public function countsAsAttended(): bool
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
     * Valores do atendimento que já aconteceu, para restringir consultas aos
     * pacientes que o profissional atendeu.
     *
     * @return list<string>
     */
    public static function valuesAttended(): array
    {
        return array_column(
            array_filter(self::cases(), fn (self $status): bool => $status->countsAsAttended()),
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
