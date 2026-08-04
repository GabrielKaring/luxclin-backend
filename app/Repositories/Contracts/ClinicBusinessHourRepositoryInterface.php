<?php

declare(strict_types=1);

namespace App\Repositories\Contracts;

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
}
