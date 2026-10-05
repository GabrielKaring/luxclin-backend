<?php

declare(strict_types=1);

use App\Enums\AppointmentStatus;

describe('AppointmentStatus — valores persistidos', function (): void {
    it('values() devolve exatamente os estados aceitos pela coluna status', function (): void {
        expect(AppointmentStatus::values())->toBe([
            'pending',
            'confirmed',
            'in_progress',
            'completed',
            'cancelled',
            'no_show',
        ]);
    });

    it('valuesFreeingAgenda() devolve apenas os estados que liberam o horário', function (): void {
        expect(AppointmentStatus::valuesFreeingAgenda())->toBe(['cancelled', 'no_show']);
    });
});

describe('AppointmentStatus — regras derivadas do estado', function (): void {
    it('libera cancelamento e check-in apenas enquanto o atendimento não começou nem foi encerrado', function (AppointmentStatus $status, bool $allowed): void {
        expect($status->isCancellable())->toBe($allowed)
            ->and($status->isCheckInable())->toBe($allowed);
    })->with([
        'pendente' => [AppointmentStatus::Pending, true],
        'confirmado' => [AppointmentStatus::Confirmed, true],
        'em atendimento' => [AppointmentStatus::InProgress, false],
        'concluído' => [AppointmentStatus::Completed, false],
        'cancelado' => [AppointmentStatus::Cancelled, false],
        'falta' => [AppointmentStatus::NoShow, false],
    ]);

    it('libera confirmação apenas enquanto o agendamento aguarda resposta do cliente', function (AppointmentStatus $status, bool $allowed): void {
        expect($status->isConfirmable())->toBe($allowed);
    })->with([
        'pendente' => [AppointmentStatus::Pending, true],
        'confirmado' => [AppointmentStatus::Confirmed, false],
        'em atendimento' => [AppointmentStatus::InProgress, false],
        'concluído' => [AppointmentStatus::Completed, false],
        'cancelado' => [AppointmentStatus::Cancelled, false],
        'falta' => [AppointmentStatus::NoShow, false],
    ]);

    it('libera a marcação de falta apenas no agendamento que continuava à espera do cliente', function (AppointmentStatus $status, bool $allowed): void {
        expect($status->isMissable())->toBe($allowed);
    })->with([
        'pendente' => [AppointmentStatus::Pending, true],
        'confirmado' => [AppointmentStatus::Confirmed, true],
        'em atendimento' => [AppointmentStatus::InProgress, false],
        'concluído' => [AppointmentStatus::Completed, false],
        'cancelado' => [AppointmentStatus::Cancelled, false],
        'falta' => [AppointmentStatus::NoShow, false],
    ]);

    it('reconhece como à espera de execução apenas os estados que ainda vão acontecer', function (AppointmentStatus $status, bool $awaits): void {
        expect($status->awaitsExecution())->toBe($awaits);
    })->with([
        'pendente' => [AppointmentStatus::Pending, true],
        'confirmado' => [AppointmentStatus::Confirmed, true],
        'em atendimento' => [AppointmentStatus::InProgress, true],
        'concluído' => [AppointmentStatus::Completed, false],
        'cancelado' => [AppointmentStatus::Cancelled, false],
        'falta' => [AppointmentStatus::NoShow, false],
    ]);

    it('conta como atendido só o agendamento cujo atendimento começou ou terminou', function (AppointmentStatus $status, bool $attended): void {
        expect($status->countsAsAttended())->toBe($attended);
    })->with([
        'pendente' => [AppointmentStatus::Pending, false],
        'confirmado' => [AppointmentStatus::Confirmed, false],
        'em atendimento' => [AppointmentStatus::InProgress, true],
        'concluído' => [AppointmentStatus::Completed, true],
        'cancelado' => [AppointmentStatus::Cancelled, false],
        'falta' => [AppointmentStatus::NoShow, false],
    ]);

    it('mantém a edição liberada só nos estados em aberto', function (AppointmentStatus $status, bool $open): void {
        expect($status->isOpen())->toBe($open);
    })->with([
        'pendente' => [AppointmentStatus::Pending, true],
        'confirmado' => [AppointmentStatus::Confirmed, true],
        'em atendimento' => [AppointmentStatus::InProgress, false],
        'concluído' => [AppointmentStatus::Completed, false],
        'cancelado' => [AppointmentStatus::Cancelled, false],
        'falta' => [AppointmentStatus::NoShow, false],
    ]);
});

describe('AppointmentStatus — contagem completada para o painel', function (): void {
    it('completa a contagem parcial com zero nos demais status, na ordem de declaração do enum', function (array $counts, array $expected): void {
        expect(AppointmentStatus::countsForAll($counts))->toBe($expected);
    })->with([
        'parcial vinda do banco' => [
            ['completed' => 4, 'pending' => 2],
            [
                'pending' => 2,
                'confirmed' => 0,
                'in_progress' => 0,
                'completed' => 4,
                'cancelled' => 0,
                'no_show' => 0,
            ],
        ],
        'dia sem nenhum agendamento' => [
            [],
            [
                'pending' => 0,
                'confirmed' => 0,
                'in_progress' => 0,
                'completed' => 0,
                'cancelled' => 0,
                'no_show' => 0,
            ],
        ],
    ]);

    it('descarta chave que não corresponde a nenhum status do enum', function (): void {
        $filled = AppointmentStatus::countsForAll(['pending' => 1, 'rescheduled' => 9]);

        expect($filled)->not->toHaveKey('rescheduled')
            ->and(array_keys($filled))->toBe(AppointmentStatus::values());
    });
});
