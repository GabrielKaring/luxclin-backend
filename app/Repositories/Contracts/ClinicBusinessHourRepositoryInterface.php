<?php

declare(strict_types=1);

namespace App\Repositories\Contracts;

interface ClinicBusinessHourRepositoryInterface
{
    /**
     * Cria os sete dias da grade da clínica, todos abertos na janela informada.
     *
     * Vale uma única vez por clínica: chamar de novo viola a unicidade por
     * clínica e dia e lança, em vez de ser ignorado — grade já semeada é
     * sintoma de erro no chamador, não algo a engolir em silêncio.
     */
    public function seedForClinic(string $clinicId, string $openingTime, string $closingTime): void;
}
