<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\Procedure;
use App\Models\User;
use Illuminate\Database\Seeder;

class ProcedureProfessionalSeeder extends Seeder
{
    /**
     * Vincula cada profissional ativo a todos os procedimentos ativos da
     * própria clínica. Idempotente: rodar de novo não duplica vínculos.
     */
    public function run(): void
    {
        $professionals = User::query()
            ->where('is_active', true)
            ->whereHas('roles', fn ($query) => $query->where('name', 'professional'))
            ->get();

        foreach ($professionals as $professional) {
            $procedureIds = Procedure::query()
                ->where('clinic_id', $professional->clinic_id)
                ->where('is_active', true)
                ->pluck('id');

            $professional->proceduresAsProfessional()->syncWithoutDetaching($procedureIds);
        }
    }
}
