<?php

declare(strict_types=1);

use App\Enums\AppointmentStatus;

function appointmentStatusesWhere(callable $rule): array
{
    return array_values(array_filter(AppointmentStatus::cases(), $rule));
}

describe('AppointmentStatus — regras derivadas do estado', function (): void {
    it('valuesFreeingAgenda() devolve apenas os estados que liberam o horário', function (): void {
        expect(AppointmentStatus::valuesFreeingAgenda())->toBe(['cancelled', 'no_show']);
    });

    it('libera cancelamento e check-in apenas enquanto o atendimento não começou nem foi encerrado', function (): void {
        $antesDoAtendimento = [AppointmentStatus::Pending, AppointmentStatus::Confirmed];

        expect(appointmentStatusesWhere(fn (AppointmentStatus $status): bool => $status->isCancellable()))->toBe($antesDoAtendimento)
            ->and(appointmentStatusesWhere(fn (AppointmentStatus $status): bool => $status->isCheckInable()))->toBe($antesDoAtendimento);
    });

    it('libera confirmação apenas enquanto o agendamento aguarda resposta do cliente', function (): void {
        expect(appointmentStatusesWhere(fn (AppointmentStatus $status): bool => $status->isConfirmable()))
            ->toBe([AppointmentStatus::Pending]);
    });

    it('libera a marcação de falta apenas no agendamento que continuava à espera do cliente', function (): void {
        expect(appointmentStatusesWhere(fn (AppointmentStatus $status): bool => $status->isMissable()))
            ->toBe([AppointmentStatus::Pending, AppointmentStatus::Confirmed]);
    });

    it('reconhece como à espera de execução apenas os estados que ainda vão acontecer', function (): void {
        expect(appointmentStatusesWhere(fn (AppointmentStatus $status): bool => $status->awaitsExecution()))
            ->toBe([AppointmentStatus::Pending, AppointmentStatus::Confirmed, AppointmentStatus::InProgress]);
    });

    it('conta como atendido só o agendamento cujo atendimento começou ou terminou', function (): void {
        expect(appointmentStatusesWhere(fn (AppointmentStatus $status): bool => $status->countsAsAttended()))
            ->toBe([AppointmentStatus::InProgress, AppointmentStatus::Completed]);
    });

    it('mantém a edição liberada só nos estados em aberto', function (): void {
        expect(appointmentStatusesWhere(fn (AppointmentStatus $status): bool => $status->isOpen()))
            ->toBe([AppointmentStatus::Pending, AppointmentStatus::Confirmed]);
    });
});

describe('AppointmentStatus — contagem completada para o painel', function (): void {
    it('completa a contagem parcial com zero nos demais status, na ordem de declaração do enum', function (): void {
        expect(AppointmentStatus::countsForAll(['completed' => 4, 'pending' => 2]))->toBe([
            'pending' => 2,
            'confirmed' => 0,
            'in_progress' => 0,
            'completed' => 4,
            'cancelled' => 0,
            'no_show' => 0,
        ]);
    });

    it('descarta chave que não corresponde a nenhum status do enum', function (): void {
        $filled = AppointmentStatus::countsForAll(['pending' => 1, 'rescheduled' => 9]);

        expect($filled)->not->toHaveKey('rescheduled')
            ->and(array_keys($filled))->toBe(AppointmentStatus::values());
    });
});
