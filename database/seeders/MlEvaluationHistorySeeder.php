<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\DTOs\Billing\ManualSubscriptionGrant;
use App\Enums\AgeBand;
use App\Enums\AppointmentStatus;
use App\Enums\ClinicRole;
use App\Enums\CommissionType;
use App\Enums\PlanCode;
use App\Models\Clinic;
use App\Models\Procedure;
use App\Models\ProfessionalProfile;
use App\Models\User;
use App\Repositories\Contracts\RoleRepositoryInterface;
use App\Services\Billing\EntitlementService;
use App\Services\Billing\ManualSubscriptionService;
use App\Services\Ml\ProcedureSequenceMaterializationService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Random\Engine\Mt19937;
use Random\Randomizer;
use RuntimeException;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

// Sob demanda, fora do DatabaseSeeder: roteiro em docs/arquitetura/16-feature-store-ml.md.
class MlEvaluationHistorySeeder extends Seeder
{
    private const SEED = 20261104;

    // A janela do desfecho (180 dias) precisa ter fechado antes de hoje.
    private const CUTOFF_DAYS_AGO = 200;

    private const HISTORY_DAYS = 540;

    private const LAST_VISIT_AFTER_CUTOFF = 195;

    private const CLIENT_ROLE = 'client';

    private const INSERT_CHUNK = 1000;

    private const EMAIL_DOMAIN = 'ml-sintetico.test';

    private const NAME_PREFIX = 'Seed sintético ML';

    // [slug, nome, CNPJ, pacientes com histórico até o corte, pacientes que voltam (null = sorteio), pacientes novas depois do corte]
    private const CLINICS = [
        ['alfa', 'Clínica Alfa', '99000001000101', 600, null, 20],
        ['beta', 'Clínica Beta', '99000002000148', 420, null, 15],
        ['gama', 'Clínica Gama', '99000003000192', 30, 18, 0],
    ];

    private const PROFESSIONALS_PER_CLINIC = 3;

    // [nome, minutos, preço, peso na popularidade]
    private const PROCEDURES = [
        ['Limpeza de pele', 60, 180.00, 30],
        ['Peeling químico', 45, 320.00, 22],
        ['Massagem modeladora', 60, 250.00, 12],
        ['Drenagem linfática', 60, 200.00, 10],
        ['Microagulhamento', 60, 450.00, 8],
        ['Toxina botulínica', 30, 1200.00, 7],
        ['Preenchimento labial', 45, 1500.00, 6],
        ['Bioestimulador de colágeno', 60, 2200.00, 5],
    ];

    // Sucessor preferido de cada procedimento, por perfil etário: o sinal acima da popularidade.
    private const NEXT_YOUNGER = [2, 3, 4, 5, 6, 7, 2, 3];

    private const NEXT_OLDER = [4, 7, 6, 4, 5, 2, 3, 5];

    private const FOLLOW_PATTERN = 0.6;

    private const SAME_DAY_EXTRA = 0.1;

    private const NOT_COMPLETED = 0.07;

    private const MISSING_BIRTH_DATE = 0.1;

    private const RETURN_CHANCE = 0.6;

    private const NON_RETURNER_NOISE = 0.3;

    private const FIRST_HOUR_UTC = 11;

    private const LAST_HOUR_UTC = 20;

    private Randomizer $random;

    private Randomizer $ids;

    /** @var array<string, true> */
    private array $occupied = [];

    public function run(RoleRepositoryInterface $roles, ManualSubscriptionService $subscriptions, EntitlementService $entitlements): void
    {
        if (app()->environment('production')) {
            throw new RuntimeException('O histórico sintético do ML não roda em produção.');
        }

        if (Clinic::withTrashed()->whereIn('document', array_column(self::CLINICS, 2))->exists()) {
            throw new RuntimeException('As clínicas sintéticas do ML já existem. Para gerar de novo, recrie o banco (migrate:fresh) antes.');
        }

        $this->random = new Randomizer(new Mt19937(self::SEED));
        $this->ids = new Randomizer(new Mt19937(self::SEED + 1));

        $cutoff = CarbonImmutable::today()->subDays(self::CUTOFF_DAYS_AGO);
        $clientRoleId = $this->clientRoleId();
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

        // Sem estatísticas do planner, a rota de unidades de avaliação leva minutos até o autovacuum passar.
        DB::statement(sprintf('ANALYZE users, %s, procedures, appointments', config('permission.table_names.model_has_roles')));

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
        $this->occupied = [];

        $clinic = new Clinic([
            'name' => sprintf('%s — %s (não representa clínica real)', self::NAME_PREFIX, $name),
            'document' => $document,
            'email' => sprintf('clinica-%s@%s', $slug, self::EMAIL_DOMAIN),
            'is_active' => true,
            'uses_commission' => false,
        ]);
        $clinic->id = $this->uuid();
        $clinic->save();

        $roles->provisionClinicRoles($clinic->id);
        $clinic = $entitlements->settleFinancialModuleSinceAtBirth($clinic, function () use ($clinic, $subscriptions): Clinic {
            $subscriptions->grantUnlessSubscribed($clinic, new ManualSubscriptionGrant(PlanCode::Premium, null, null));

            return $clinic;
        });

        app(PermissionRegistrar::class)->setPermissionsTeamId($clinic->id);

        $this->staff($clinic, $slug, 'owner', 'Responsável sintética', ClinicRole::Owner);
        $professionals = [];

        for ($index = 1; $index <= self::PROFESSIONALS_PER_CLINIC; $index++) {
            $professional = $this->staff($clinic, $slug, "profissional-{$index}", "Profissional sintética {$index}", ClinicRole::Professional);
            ProfessionalProfile::create(['user_id' => $professional->id, 'clinic_id' => $clinic->id, 'job_title' => 'Esteticista']);
            $professionals[] = $professional->id;
        }

        $procedures = $this->procedures($clinic);
        $returning = $this->returningFlags($patients, $returners);

        $users = [];
        $appointments = [];
        $withoutBirthDate = 0;

        for ($index = 0; $index < $patients + $newcomers; $index++) {
            $isNewcomer = $index >= $patients;
            $birthDate = $this->birthDate($cutoff);
            $withoutBirthDate += $birthDate === null ? 1 : 0;
            $nextMap = $this->nextMap($birthDate, $cutoff);

            $visits = $isNewcomer
                ? $this->newcomerVisits($cutoff)
                : $this->historyVisits($cutoff, $returning[$index]);

            $clientId = $this->uuid();
            $createdAt = $visits[0][0]->subDays($this->random->getInt(0, 14))->setTime(10, 0);

            $users[] = [
                'id' => $clientId,
                'clinic_id' => $clinic->id,
                'name' => sprintf('Paciente sintética %s %04d', ucfirst($slug), $index + 1),
                'email' => sprintf('paciente-%04d@%s.%s', $index + 1, $slug, self::EMAIL_DOMAIN),
                'is_active' => true,
                'birth_date' => $birthDate?->toDateString(),
                'created_at' => $createdAt,
                'updated_at' => $createdAt,
            ];

            array_push($appointments, ...$this->appointmentsFor($clinic->id, $clientId, $visits, $nextMap, $procedures, $professionals));
        }

        $this->insert('users', $users);
        $this->insert(config('permission.table_names.model_has_roles'), array_map(fn (array $user): array => [
            config('permission.column_names.role_pivot_key') ?? 'role_id' => $clientRoleId,
            'model_type' => (new User)->getMorphClass(),
            config('permission.column_names.model_morph_key') => $user['id'],
            config('permission.column_names.team_foreign_key') => $clinic->id,
        ], $users));
        $this->insert('appointments', $appointments);

        return [
            $clinic->name,
            $clinic->id,
            $patients,
            count(array_filter($returning)),
            $withoutBirthDate,
            count($appointments),
        ];
    }

    private function staff(Clinic $clinic, string $slug, string $handle, string $name, ClinicRole $role): User
    {
        $user = new User([
            'name' => $name,
            'email' => sprintf('%s@%s.%s', $handle, $slug, self::EMAIL_DOMAIN),
            'password' => 'password',
            'clinic_id' => $clinic->id,
            'is_active' => true,
        ]);
        $user->id = $this->uuid();
        $user->email_verified_at = now();
        $user->save();
        $user->syncRoles([$role]);

        return $user;
    }

    /**
     * @return list<array{id: string, duration: int, price: float}>
     */
    private function procedures(Clinic $clinic): array
    {
        return array_map(function (array $data) use ($clinic): array {
            [$name, $duration, $price] = $data;

            $procedure = new Procedure([
                'clinic_id' => $clinic->id,
                'name' => $name,
                'description' => 'Procedimento do histórico sintético do ML.',
                'duration_minutes' => $duration,
                'price' => $price,
                'commission_type' => CommissionType::Percentage,
                'commission_value' => 10.00,
                'available_online' => true,
                'is_active' => true,
            ]);
            $procedure->id = $this->uuid();
            $procedure->save();

            return ['id' => $procedure->id, 'duration' => $duration, 'price' => $price];
        }, self::PROCEDURES);
    }

    // Quem volta depois do corte vira unidade; com número fixo, a contagem sai exata.
    /**
     * @return list<bool>
     */
    private function returningFlags(int $patients, ?int $returners): array
    {
        $flags = [];

        for ($index = 0; $index < $patients; $index++) {
            $flags[] = $returners === null ? $this->chance(self::RETURN_CHANCE) : $index < $returners;
        }

        return $flags;
    }

    private function birthDate(CarbonImmutable $cutoff): ?CarbonImmutable
    {
        if ($this->chance(self::MISSING_BIRTH_DATE)) {
            return null;
        }

        $bands = AgeBand::cases();
        $index = $this->weighted(array_map($this->bandWeight(...), $bands));
        $age = $bands[$index]->value + $this->random->getInt(0, $bands[$index + 1]->value - $bands[$index]->value - 1);

        return $cutoff->subYears($age)->subDays($this->random->getInt(1, 360));
    }

    private function bandWeight(AgeBand $band): int
    {
        return match ($band) {
            AgeBand::Under18, AgeBand::From65Up => 0,
            AgeBand::From18To24, AgeBand::From55To64 => 6,
            AgeBand::From25To34, AgeBand::From35To44 => 34,
            AgeBand::From45To54 => 20,
        };
    }

    /**
     * @return list<int>
     */
    private function nextMap(?CarbonImmutable $birthDate, CarbonImmutable $cutoff): array
    {
        $younger = $birthDate === null
            ? $this->chance(0.5)
            : AgeBand::onDate($birthDate->toDateString(), $cutoff)->value < AgeBand::From35To44->value;

        return $younger ? self::NEXT_YOUNGER : self::NEXT_OLDER;
    }

    // A primeira visita é concluída, para haver histórico em T. Quem não volta às vezes tem um
    // cancelamento no horizonte ou uma visita logo depois dele, que não são retorno.
    /**
     * @return list<array{0: CarbonImmutable, 1: bool, 2?: bool}> [dia, concluída obrigatoriamente, cancelada obrigatoriamente]
     */
    private function historyVisits(CarbonImmutable $cutoff, bool $returns): array
    {
        $visits = $this->visitsFrom($cutoff->subDays($this->random->getInt(30, self::HISTORY_DAYS)), $cutoff);

        if ($returns) {
            return [...$visits, ...$this->visitsFrom($cutoff->addDays($this->random->getInt(7, 150)), $cutoff->addDays(self::LAST_VISIT_AFTER_CUTOFF))];
        }

        if ($this->chance(self::NON_RETURNER_NOISE)) {
            $outsideHorizon = $this->chance(0.5);
            $visits[] = [
                $outsideHorizon
                    ? $cutoff->addDays($this->random->getInt(ProcedureSequenceMaterializationService::HORIZON_DAYS + 1, self::LAST_VISIT_AFTER_CUTOFF))
                    : $cutoff->addDays($this->random->getInt(1, ProcedureSequenceMaterializationService::HORIZON_DAYS)),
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
        return $this->visitsFrom($cutoff->addDays($this->random->getInt(1, 150)), $cutoff->addDays(self::LAST_VISIT_AFTER_CUTOFF));
    }

    /**
     * @return list<array{0: CarbonImmutable, 1: bool}> a primeira concluída obrigatoriamente
     */
    private function visitsFrom(CarbonImmutable $day, CarbonImmutable $until): array
    {
        $visits = [[$day, true]];

        while (($day = $day->addDays($this->random->getInt(25, 100)))->lessThanOrEqualTo($until)) {
            $visits[] = [$day, false];
        }

        return $visits;
    }

    /**
     * @param  list<array{0: CarbonImmutable, 1: bool, 2?: bool}>  $visits  [dia, concluída obrigatoriamente, cancelada obrigatoriamente]
     * @param  list<int>  $nextMap
     * @param  list<array{id: string, duration: int, price: float}>  $procedures
     * @param  list<string>  $professionals
     * @return list<array<string, mixed>>
     */
    private function appointmentsFor(string $clinicId, string $clientId, array $visits, array $nextMap, array $procedures, array $professionals): array
    {
        $rows = [];
        $last = null;
        $weights = array_column(self::PROCEDURES, 3);

        foreach ($visits as $visit) {
            [$day, $mustComplete] = $visit;
            $mustCancel = $visit[2] ?? false;

            $status = match (true) {
                $mustCancel => AppointmentStatus::Cancelled,
                $mustComplete => AppointmentStatus::Completed,
                $this->chance(self::NOT_COMPLETED) => $this->chance(0.5) ? AppointmentStatus::Cancelled : AppointmentStatus::NoShow,
                default => AppointmentStatus::Completed,
            };

            $chosen = [$last !== null && $this->chance(self::FOLLOW_PATTERN) ? $nextMap[$last] : $this->weighted($weights)];

            if ($status === AppointmentStatus::Completed && $this->chance(self::SAME_DAY_EXTRA)) {
                $extra = $this->weighted($weights);

                if ($extra !== $chosen[0]) {
                    $chosen[] = $extra;
                }
            }

            [$professionalId, $startsAt] = $this->book($day, $professionals, count($chosen));

            foreach ($chosen as $position => $procedureIndex) {
                $rows[] = $this->appointmentRow($clinicId, $clientId, $professionalId, $startsAt->addHours($position), $status, $procedures[$procedureIndex]);
            }

            if ($status === AppointmentStatus::Completed) {
                $last = $chosen[array_key_last($chosen)];
            }
        }

        return $rows;
    }

    /**
     * @param  array{id: string, duration: int, price: float}  $procedure
     * @return array<string, mixed>
     */
    private function appointmentRow(string $clinicId, string $clientId, string $professionalId, CarbonImmutable $startsAt, AppointmentStatus $status, array $procedure): array
    {
        $createdAt = $startsAt->subDays($this->random->getInt(1, 20));

        return [
            'id' => $this->uuid(),
            'clinic_id' => $clinicId,
            'client_id' => $clientId,
            'professional_id' => $professionalId,
            'procedure_id' => $procedure['id'],
            'starts_at' => $startsAt,
            'ends_at' => $startsAt->addMinutes($procedure['duration']),
            'status' => $status->value,
            'price' => $procedure['price'],
            'cancelled_at' => $status === AppointmentStatus::Cancelled ? $startsAt->subDay() : null,
            'created_at' => $createdAt,
            'updated_at' => $startsAt,
        ];
    }

    // Blocos de uma hora, e nenhum procedimento passa disso: a constraint de agenda por profissional
    // fica satisfeita. Os procedimentos do mesmo dia saem em horas seguidas com a mesma profissional.
    /**
     * @param  list<string>  $professionals
     * @return array{0: string, 1: CarbonImmutable}
     */
    private function book(CarbonImmutable $day, array $professionals, int $length): array
    {
        $hours = self::LAST_HOUR_UTC - self::FIRST_HOUR_UTC + 1;
        $slots = $hours * count($professionals);
        $offset = $this->random->getInt(0, $slots - 1);

        for ($attempt = 0; $attempt < $slots; $attempt++) {
            $slot = ($offset + $attempt) % $slots;
            $professionalId = $professionals[intdiv($slot, $hours)];
            $hour = self::FIRST_HOUR_UTC + $slot % $hours;
            $keys = array_map(
                fn (int $step): string => sprintf('%s|%s|%d', $professionalId, $day->toDateString(), $hour + $step),
                range(0, $length - 1),
            );

            if ($hour + $length - 1 <= self::LAST_HOUR_UTC && array_filter($keys, fn (string $key): bool => isset($this->occupied[$key])) === []) {
                $this->occupied += array_fill_keys($keys, true);

                return [$professionalId, $day->setTime($hour, 0)];
            }
        }

        return $this->book($day->addDay(), $professionals, $length);
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     */
    private function insert(string $table, array $rows): void
    {
        foreach (array_chunk($rows, self::INSERT_CHUNK) as $chunk) {
            DB::table($table)->insert($chunk);
        }
    }

    private function clientRoleId(): int
    {
        return (int) Role::query()
            ->whereNull(config('permission.column_names.team_foreign_key'))
            ->where('name', self::CLIENT_ROLE)
            ->where('guard_name', 'api')
            ->valueOrFail('id');
    }

    /**
     * @param  list<int>  $weights
     */
    private function weighted(array $weights): int
    {
        $pick = $this->random->getInt(1, array_sum($weights));

        foreach ($weights as $index => $weight) {
            $pick -= $weight;

            if ($pick <= 0) {
                return $index;
            }
        }

        return array_key_last($weights);
    }

    private function chance(float $probability): bool
    {
        return $this->random->nextFloat() < $probability;
    }

    // Semente própria: banco recriado devolve os mesmos tenant_id que o ML recebe em --tenant-id.
    private function uuid(): string
    {
        $bytes = $this->ids->getBytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0F) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3F) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
