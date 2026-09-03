<?php

declare(strict_types=1);

namespace App\Repositories\Contracts;

use App\Exceptions\ClinicScheduleException;
use App\Models\ClinicBusinessHour;
use Illuminate\Support\Collection;

interface ClinicBusinessHourRepositoryInterface
{
    /**
     * Grade semanal da clínica, indexada pelo valor do dia da semana.
     *
     * Devolve a semana inteira de uma vez porque quem pergunta pelo dia do
     * agendamento costuma precisar, no mesmo passo, dos outros dias — é o que
     * responde qual é a próxima data atendida.
     *
     * @return Collection<int, ClinicBusinessHour>
     */
    public function forClinic(string $clinicId): Collection;

    /**
     * Cria os sete dias da grade da clínica, todos abertos na janela informada.
     *
     * Vale uma única vez por clínica: chamar de novo viola a unicidade por
     * clínica e dia e lança, em vez de ser ignorado — grade já semeada é
     * sintoma de erro no chamador, não algo a engolir em silêncio.
     */
    public function seedForClinic(string $clinicId, string $openingTime, string $closingTime): void;

    /**
     * Regrava a grade da clínica com os dias informados.
     *
     * Dia sem linha na grade lança, em vez de virar um `UPDATE` que não acerta
     * nada: salvar a configuração e receber 200 sem ter gravado seria pior do
     * que falhar — a clínica passaria a operar por uma grade que ninguém sabe
     * que não existe.
     *
     * @param  list<array{weekday: int, is_open: bool, opening_time: string|null, closing_time: string|null}>  $days
     *
     * @throws ClinicScheduleException
     */
    public function syncForClinic(string $clinicId, array $days): void;

    /**
     * Aplica uma janela única aos dias atendidos da grade.
     *
     * É o que mantém a tela da janela padrão dizendo a verdade enquanto ela não
     * é substituída pela da grade: quem a edita espera que o horário passe a
     * valer, e não que vire um número decorativo. Dia não atendido não é tocado
     * — continua fechado e sem janela.
     */
    public function applyWindowForClinic(string $clinicId, string $openingTime, string $closingTime): void;
}
