<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\DTOs\Billing\ManualSubscriptionGrant;
use App\Enums\ClinicRole;
use App\Enums\PlanCode;
use App\Models\Clinic;
use App\Repositories\Contracts\RoleRepositoryInterface;
use App\Services\Billing\EntitlementService;
use App\Services\Billing\ManualSubscriptionService;
use App\Services\Ml\ProcedureSequenceMaterializationService;
use Carbon\CarbonImmutable;
use Database\Seeders\Support\SyntheticMlHistory;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Spatie\Permission\PermissionRegistrar;

// Sob demanda, fora do DatabaseSeeder: roteiro em docs/arquitetura/16-feature-store-ml.md.
class MlEvaluationHistorySeeder extends Seeder
{
    private const SEED = 20261104;

    // A janela do desfecho (180 dias) precisa ter fechado antes de hoje.
    private const CUTOFF_DAYS_AGO = 200;

    private const HISTORY_DAYS = 540;

    private const LAST_VISIT_AFTER_CUTOFF = 195;

    private const NAME_PREFIX = 'Seed sintético ML';

    private const STAFF_PASSWORD = 'password';

    // [slug, nome, CNPJ, pacientes com histórico até o corte, pacientes que voltam (null = sorteio), pacientes novas depois do corte]
    private const CLINICS = [
        ['alfa', 'Clínica Alfa', '99000001000101', 600, null, 20],
        ['beta', 'Clínica Beta', '99000002000148', 420, null, 15],
        ['gama', 'Clínica Gama', '99000003000192', 30, 18, 0],
    ];

    private const RETURN_CHANCE = 0.6;

    private const NON_RETURNER_NOISE = 0.3;

    private SyntheticMlHistory $history;

    public function run(RoleRepositoryInterface $roles, ManualSubscriptionService $subscriptions, EntitlementService $entitlements): void
    {
        if (app()->environment('production')) {
            throw new RuntimeException('O histórico sintético do ML não roda em produção.');
        }

        if (Clinic::withTrashed()->whereIn('document', array_column(self::CLINICS, 2))->exists()) {
            throw new RuntimeException('As clínicas sintéticas do ML já existem. Para gerar de novo, recrie o banco (migrate:fresh) antes.');
        }

        $this->history = new SyntheticMlHistory(self::SEED);

        $cutoff = CarbonImmutable::today()->subDays(self::CUTOFF_DAYS_AGO);
        $clientRoleId = $this->history->clientRoleId();
        $summary = [];

        foreach (self::CLINICS as [$slug, $name, $document, $patients, $returners, $newcomers]) {
            $summary[] = DB::transaction(fn (): array => $this->seedClinic(
                $roles,
                $subscriptions,
                $entitlements,
                $clientRoleId,
                $cutoff,
                $slug,
                $name,
                $document,
                $patients,
                $returners,
                $newcomers,
            ));
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->command->info(sprintf('Data de corte T: %s (janela do desfecho fechada em %s).', $cutoff->toDateString(), $cutoff->addDays(ProcedureSequenceMaterializationService::HORIZON_DAYS)->toDateString()));
        $this->command->table(
            ['Clínica', 'tenant_id', 'Pacientes até T', 'Voltam depois de T', 'Sem nascimento', 'Atendimentos'],
            $summary,
        );
        $this->command->info(sprintf('Próximo passo: sail artisan ml:build-features --date=%s', $cutoff->toDateString()));
    }

    /**
     * @return list<int|string>
     */
    private function seedClinic(
        RoleRepositoryInterface $roles,
        ManualSubscriptionService $subscriptions,
        EntitlementService $entitlements,
        int $clientRoleId,
        CarbonImmutable $cutoff,
        string $slug,
        string $name,
        string $document,
        int $patients,
        ?int $returners,
        int $newcomers,
    ): array {
        $clinic = new Clinic([
            'name' => sprintf('%s — %s (não representa clínica real)', self::NAME_PREFIX, $name),
            'document' => $document,
            'email' => sprintf('clinica-%s@%s', $slug, SyntheticMlHistory::EMAIL_DOMAIN),
            'is_active' => true,
            'uses_commission' => false,
        ]);
        $clinic->id = $this->history->uuid();
        $clinic->save();

        $roles->provisionClinicRoles($clinic->id);
        $clinic = $entitlements->settleFinancialModuleSinceAtBirth($clinic, function () use ($clinic, $subscriptions): Clinic {
            $subscriptions->grantUnlessSubscribed($clinic, new ManualSubscriptionGrant(PlanCode::Premium, null, null));

            return $clinic;
        });

        app(PermissionRegistrar::class)->setPermissionsTeamId($clinic->id);

        $this->history->staff($clinic, $slug, 'owner', 'Responsável sintética', ClinicRole::Owner, self::STAFF_PASSWORD);
        $professionals = $this->history->professionals($clinic, $slug, 'Profissional sintética %d', self::STAFF_PASSWORD);
        $procedures = $this->history->procedures($clinic);
        $returning = $this->returningFlags($patients, $returners);

        $users = [];
        $appointments = [];

        for ($index = 0; $index < $patients + $newcomers; $index++) {
            $isNewcomer = $index >= $patients;

            [$user, $rows] = $this->history->patient(
                $clinic->id,
                $slug,
                $index + 1,
                $cutoff,
                fn (): array => $isNewcomer
                    ? $this->newcomerVisits($cutoff)
                    : $this->historyVisits($cutoff, $returning[$index]),
                $procedures,
                $professionals,
            );

            $users[] = $user;
            array_push($appointments, ...$rows);
        }

        $this->history->insertPatients($clinic->id, $users, $appointments, $clientRoleId);

        return [
            $clinic->name,
            $clinic->id,
            $patients,
            count(array_filter($returning)),
            count(array_filter($users, fn (array $user): bool => $user['birth_date'] === null)),
            count($appointments),
        ];
    }

    // Quem volta depois do corte vira unidade; com número fixo, a contagem sai exata.
    /**
     * @return list<bool>
     */
    private function returningFlags(int $patients, ?int $returners): array
    {
        $flags = [];

        for ($index = 0; $index < $patients; $index++) {
            $flags[] = $returners === null ? $this->history->chance(self::RETURN_CHANCE) : $index < $returners;
        }

        return $flags;
    }

    // A primeira visita é concluída, para haver histórico em T. Quem não volta às vezes tem um
    // cancelamento no horizonte ou uma visita logo depois dele, que não são retorno.
    /**
     * @return list<array{0: CarbonImmutable, 1: bool, 2?: bool}> [dia, concluída obrigatoriamente, cancelada obrigatoriamente]
     */
    private function historyVisits(CarbonImmutable $cutoff, bool $returns): array
    {
        $visits = $this->history->visitsFrom($cutoff->subDays($this->history->int(30, self::HISTORY_DAYS)), $cutoff);

        if ($returns) {
            return [...$visits, ...$this->history->visitsFrom($cutoff->addDays($this->history->int(7, 150)), $cutoff->addDays(self::LAST_VISIT_AFTER_CUTOFF))];
        }

        if ($this->history->chance(self::NON_RETURNER_NOISE)) {
            $outsideHorizon = $this->history->chance(0.5);
            $visits[] = [
                $outsideHorizon
                    ? $cutoff->addDays($this->history->int(ProcedureSequenceMaterializationService::HORIZON_DAYS + 1, self::LAST_VISIT_AFTER_CUTOFF))
                    : $cutoff->addDays($this->history->int(1, ProcedureSequenceMaterializationService::HORIZON_DAYS)),
                $outsideHorizon,
                ! $outsideHorizon,
            ];
        }

        return $visits;
    }

    // Chegou depois do corte: sem snapshot em T, não vira unidade.
    /**
     * @return list<array{0: CarbonImmutable, 1: bool}>
     */
    private function newcomerVisits(CarbonImmutable $cutoff): array
    {
        return $this->history->visitsFrom($cutoff->addDays($this->history->int(1, 150)), $cutoff->addDays(self::LAST_VISIT_AFTER_CUTOFF));
    }
}
