<?php

declare(strict_types=1);

namespace Database\Seeders\Support;

use App\Enums\AgeBand;
use App\Enums\AppointmentStatus;
use App\Enums\ClinicRole;
use App\Enums\CommissionType;
use App\Models\Clinic;
use App\Models\Procedure;
use App\Models\ProfessionalProfile;
use App\Models\User;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Facades\DB;
use Random\Engine\Mt19937;
use Random\Randomizer;
use Spatie\Permission\Models\Role;

// Gerador de histórico sintético de atendimentos para o ML: mesma semente, mesma sequência de sorteios.
final class SyntheticMlHistory
{
    public const EMAIL_DOMAIN = 'ml-sintetico.test';

    private const CLIENT_ROLE = 'client';

    private const INSERT_CHUNK = 1000;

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

    private const FIRST_HOUR_UTC = 11;

    private const LAST_HOUR_UTC = 20;

    private readonly Randomizer $random;

    private readonly Randomizer $ids;

    /** @var array<string, true> */
    private array $occupied = [];

    public function __construct(int $seed)
    {
        $this->random = new Randomizer(new Mt19937($seed));
        $this->ids = new Randomizer(new Mt19937($seed + 1));
    }

    public static function emailDomain(string $slug): string
    {
        return sprintf('%s.%s', $slug, self::EMAIL_DOMAIN);
    }

    public function staff(Clinic $clinic, string $slug, string $handle, string $name, ClinicRole $role, ?string $password): User
    {
        $user = new User([
            'name' => $name,
            'email' => sprintf('%s@%s', $handle, self::emailDomain($slug)),
            'password' => $password,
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
     * @param  string  $nameFormat  recebe o número da profissional
     * @return list<string>
     */
    public function professionals(Clinic $clinic, string $slug, string $nameFormat, ?string $password): array
    {
        $professionals = [];

        for ($index = 1; $index <= self::PROFESSIONALS_PER_CLINIC; $index++) {
            $professional = $this->staff($clinic, $slug, "profissional-{$index}", sprintf($nameFormat, $index), ClinicRole::Professional, $password);
            ProfessionalProfile::create(['user_id' => $professional->id, 'clinic_id' => $clinic->id, 'job_title' => 'Esteticista']);
            $professionals[] = $professional->id;
        }

        return $professionals;
    }

    /**
     * @return list<array{id: string, duration: int, price: float}>
     */
    public function procedures(Clinic $clinic): array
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

    /**
     * A idade é sorteada na data de `$anchor`.
     *
     * @param  Closure(): list<array{0: CarbonImmutable, 1: bool, 2?: bool}>  $visits  [dia, concluída obrigatoriamente, cancelada obrigatoriamente]
     * @param  list<array{id: string, duration: int, price: float}>  $procedures
     * @param  list<string>  $professionals
     * @return array{0: array<string, mixed>, 1: list<array<string, mixed>>} [linha de users, linhas de appointments]
     */
    public function patient(string $clinicId, string $slug, int $number, CarbonImmutable $anchor, Closure $visits, array $procedures, array $professionals): array
    {
        $birthDate = $this->birthDate($anchor);
        $nextMap = $this->nextMap($birthDate, $anchor);
        $history = $visits();

        $clientId = $this->uuid();
        $createdAt = $history[0][0]->subDays($this->int(0, 14))->setTime(10, 0);

        $user = [
            'id' => $clientId,
            'clinic_id' => $clinicId,
            'name' => sprintf('Paciente sintética %s %04d', ucfirst($slug), $number),
            'email' => sprintf('paciente-%04d@%s', $number, self::emailDomain($slug)),
            'is_active' => true,
            'birth_date' => $birthDate?->toDateString(),
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ];

        return [$user, $this->appointmentsFor($clinicId, $clientId, $history, $nextMap, $procedures, $professionals)];
    }

    /**
     * @param  list<array<string, mixed>>  $users
     * @param  list<array<string, mixed>>  $appointments
     */
    public function insertPatients(string $clinicId, array $users, array $appointments, int $clientRoleId): void
    {
        $this->insert('users', $users);
        $this->insert(config('permission.table_names.model_has_roles'), array_map(fn (array $user): array => [
            config('permission.column_names.role_pivot_key') ?? 'role_id' => $clientRoleId,
            'model_type' => (new User)->getMorphClass(),
            config('permission.column_names.model_morph_key') => $user['id'],
            config('permission.column_names.team_foreign_key') => $clinicId,
        ], $users));
        $this->insert('appointments', $appointments);
    }

    public function clientRoleId(): int
    {
        return (int) Role::query()
            ->whereNull(config('permission.column_names.team_foreign_key'))
            ->where('name', self::CLIENT_ROLE)
            ->where('guard_name', 'api')
            ->valueOrFail('id');
    }

    /**
     * @return list<array{0: CarbonImmutable, 1: bool}> a primeira concluída obrigatoriamente
     */
    public function visitsFrom(CarbonImmutable $day, CarbonImmutable $until): array
    {
        $visits = [[$day, true]];

        while (($day = $day->addDays($this->int(25, 100)))->lessThanOrEqualTo($until)) {
            $visits[] = [$day, false];
        }

        return $visits;
    }

    public function int(int $min, int $max): int
    {
        return $this->random->getInt($min, $max);
    }

    public function chance(float $probability): bool
    {
        return $this->random->nextFloat() < $probability;
    }

    // Semente própria: banco recriado devolve os mesmos ids.
    public function uuid(): string
    {
        $bytes = $this->ids->getBytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0F) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3F) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    private function birthDate(CarbonImmutable $anchor): ?CarbonImmutable
    {
        if ($this->chance(self::MISSING_BIRTH_DATE)) {
            return null;
        }

        $bands = AgeBand::cases();
        $index = $this->weighted(array_map($this->bandWeight(...), $bands));
        $age = $bands[$index]->value + $this->int(0, $bands[$index + 1]->value - $bands[$index]->value - 1);

        return $anchor->subYears($age)->subDays($this->int(1, 360));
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
    private function nextMap(?CarbonImmutable $birthDate, CarbonImmutable $anchor): array
    {
        $younger = $birthDate === null
            ? $this->chance(0.5)
            : AgeBand::onDate($birthDate->toDateString(), $anchor)->value < AgeBand::From35To44->value;

        return $younger ? self::NEXT_YOUNGER : self::NEXT_OLDER;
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
        $createdAt = $startsAt->subDays($this->int(1, 20));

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
        $offset = $this->int(0, $slots - 1);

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

    /**
     * @param  list<int>  $weights
     */
    private function weighted(array $weights): int
    {
        $pick = $this->int(1, array_sum($weights));

        foreach ($weights as $index => $weight) {
            $pick -= $weight;

            if ($pick <= 0) {
                return $index;
            }
        }

        return array_key_last($weights);
    }
}
