<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\Clinic;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\Support\SyntheticMlHistory;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Spatie\Permission\PermissionRegistrar;

// Chamado pelo demo:seed-ml-history: roteiro em docs/arquitetura/16-feature-store-ml.md.
class MlDemoHistorySeeder extends Seeder
{
    // Diferente da semente do MlEvaluationHistorySeeder, para os ids não colidirem no mesmo banco.
    private const SEED = 20261126;

    private const SLUG = 'demo';

    private const PATIENTS = 600;

    // Acima dos 90 dias de histórico que o ML exige.
    private const FIRST_VISIT_MIN_DAYS_AGO = 120;

    private const FIRST_VISIT_MAX_DAYS_AGO = 540;

    // Tudo no passado: nenhum atendimento pendente, nenhum lembrete.
    private const LAST_VISIT_DAYS_AGO = 2;

    /**
     * @return array{patients: int, appointments: int, without_birth_date: int}
     */
    public function run(Clinic $clinic): array
    {
        if (! $clinic->exists) {
            throw new RuntimeException('O histórico sintético de demonstração precisa de uma clínica existente: rode pelo demo:seed-ml-history.');
        }

        // Os e-mails são fixos e únicos no banco inteiro: o histórico cabe numa clínica só.
        if (User::withTrashed()->where('email', 'like', '%@'.SyntheticMlHistory::emailDomain(self::SLUG))->exists()) {
            throw new RuntimeException('O histórico sintético de demonstração já foi gravado neste banco. Nada foi alterado.');
        }

        $history = new SyntheticMlHistory(self::SEED);
        $today = CarbonImmutable::today();
        $clientRoleId = $history->clientRoleId();

        $summary = DB::transaction(function () use ($clinic, $history, $today, $clientRoleId): array {
            app(PermissionRegistrar::class)->setPermissionsTeamId($clinic->id);

            $professionals = $history->professionals($clinic, self::SLUG, 'Profissional Demo %d (sintética)', null);
            $procedures = $history->procedures($clinic);

            $users = [];
            $appointments = [];

            for ($number = 1; $number <= self::PATIENTS; $number++) {
                [$user, $rows] = $history->patient(
                    $clinic->id,
                    self::SLUG,
                    $number,
                    $today,
                    fn (): array => $history->visitsFrom(
                        $today->subDays($history->int(self::FIRST_VISIT_MIN_DAYS_AGO, self::FIRST_VISIT_MAX_DAYS_AGO)),
                        $today->subDays(self::LAST_VISIT_DAYS_AGO),
                    ),
                    $procedures,
                    $professionals,
                );

                $users[] = $user;
                array_push($appointments, ...$rows);
            }

            $history->insertPatients($clinic->id, $users, $appointments, $clientRoleId);

            return [
                'patients' => count($users),
                'appointments' => count($appointments),
                'without_birth_date' => count(array_filter($users, fn (array $user): bool => $user['birth_date'] === null)),
            ];
        });

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $summary;
    }
}
