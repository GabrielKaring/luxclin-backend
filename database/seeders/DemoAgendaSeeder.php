<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\DTOs\Billing\ManualSubscriptionGrant;
use App\Enums\AppointmentStatus;
use App\Enums\ClinicRole;
use App\Enums\CommissionType;
use App\Enums\PlanCode;
use App\Models\Appointment;
use App\Models\Clinic;
use App\Models\Procedure;
use App\Models\ProfessionalProfile;
use App\Models\Room;
use App\Models\User;
use App\Repositories\Contracts\RoleRepositoryInterface;
use App\Services\Billing\ManualSubscriptionService;
use App\Services\Financial\CommissionService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Seeder;
use Illuminate\Support\Collection;
use Spatie\Permission\PermissionRegistrar;

class DemoAgendaSeeder extends Seeder
{
    private const CLIENT_ROLE = 'client';

    private const PROFESSIONALS = [
        ['Letícia Prado', 'leticia@luxclin.app.br'],
        ['Carolina Dias', 'carolina@luxclin.app.br'],
        ['Henrique Salles', 'henrique@luxclin.app.br'],
    ];

    private const CLIENTS = [
        'Beatriz Almeida',
        'Helena Vieira',
        'Camila Santos',
        'Patrícia Moraes',
        'Larissa Costa',
        'Roberta Lima',
        'Júlia Carvalho',
        'Mariana Rocha',
        'Amanda Ferraz',
    ];

    private const PROCEDURES = [
        ['Limpeza de pele', 60, 180.00],
        ['Peeling químico', 45, 320.00],
        ['Massagem modeladora', 90, 250.00],
    ];

    private const ROOMS = ['Sala 1', 'Sala 2', 'Sala 3'];

    private const HOURS = [9, 11, 14];

    private const STATUSES = [
        AppointmentStatus::Confirmed,
        AppointmentStatus::Pending,
        AppointmentStatus::Confirmed,
    ];

    public function run(RoleRepositoryInterface $roles, ManualSubscriptionService $subscriptions): void
    {
        $clinic = Clinic::first();

        if (! $clinic) {
            $this->command->error('Nenhuma clínica encontrada. Rode o TestUsersSeeder antes.');

            return;
        }

        if ($clinic->access_status->isConvertible()) {
            $this->command->error('A primeira clínica está em teste gratuito e não recebe assinatura manual. Converta-a com clinic:convert-trial antes.');

            return;
        }

        $roles->provisionClinicRoles($clinic->id);
        $subscriptions->grantUnlessSubscribed($clinic, new ManualSubscriptionGrant(PlanCode::Premium, null, null));

        app(PermissionRegistrar::class)->setPermissionsTeamId($clinic->id);

        $professionals = collect(self::PROFESSIONALS)->map(function (array $data) use ($clinic) {
            [$name, $email] = $data;

            $professional = User::updateOrCreate(
                ['email' => $email],
                [
                    'name' => $name,
                    'password' => 'password',
                    'clinic_id' => $clinic->id,
                    'is_active' => true,
                    'email_verified_at' => now(),
                ]
            );
            $professional->syncRoles([ClinicRole::Professional]);
            ProfessionalProfile::firstOrCreate(
                ['user_id' => $professional->id],
                ['clinic_id' => $clinic->id, 'job_title' => 'Esteticista'],
            );

            return $professional;
        });

        $clients = collect(self::CLIENTS)->map(function (string $name, int $index) use ($clinic) {
            $client = User::updateOrCreate(
                ['email' => sprintf('paciente%d@luxclin.app.br', $index + 1)],
                [
                    'name' => $name,
                    'password' => 'password',
                    'clinic_id' => $clinic->id,
                    'is_active' => true,
                    'email_verified_at' => now(),
                ]
            );
            $client->syncRoles([self::CLIENT_ROLE]);

            return $client;
        });

        $procedures = collect(self::PROCEDURES)->map(fn (array $data) => Procedure::updateOrCreate(
            ['clinic_id' => $clinic->id, 'name' => $data[0]],
            [
                'description' => 'Procedimento de demonstração.',
                'duration_minutes' => $data[1],
                'price' => $data[2],
                'commission_type' => CommissionType::Percentage,
                'commission_value' => 10.00,
                'available_online' => true,
                'is_active' => true,
            ]
        ));

        $rooms = collect(self::ROOMS)->map(fn (string $name) => Room::updateOrCreate(
            ['clinic_id' => $clinic->id, 'name' => $name],
            ['capacity' => 2, 'is_active' => true]
        ));

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $today = CarbonImmutable::now($clinic->timezone ?? 'America/Sao_Paulo')->startOfDay();
        $created = 0;

        // Hoje: um atendimento já concluído (alimenta o faturamento), um em
        // andamento e um confirmado mais tarde.
        $todayStatuses = [
            AppointmentStatus::Completed,
            AppointmentStatus::Confirmed,
            AppointmentStatus::Pending,
        ];

        foreach (self::HOURS as $slot => $hour) {
            $procedure = $procedures[$slot % $procedures->count()];
            $startsAt = $today->setTime($hour, 0);

            $placed = $this->place(
                clinic: $clinic,
                professionals: $professionals,
                rooms: $rooms,
                preferred: $slot,
                client: $clients[$slot],
                procedure: $procedure,
                startsAt: $startsAt,
                status: $todayStatuses[$slot],
            );
            $created += $placed === null ? 0 : 1;
        }

        // Próximas horas: o painel do dia e o bloco "Próximas 4 horas" só
        // mostram o que ainda está por vir, então estes acompanham o relógio.
        $now = CarbonImmutable::now($clinic->timezone ?? 'America/Sao_Paulo');
        $next = $now->minute < 30
            ? $now->setTime($now->hour, 30)
            : $now->addHour()->setTime($now->addHour()->hour, 0);

        foreach ([0, 1, 2] as $slot) {
            $procedure = $procedures[$slot % $procedures->count()];
            $startsAt = $next->addMinutes($slot * 60)->setSecond(0);

            $placed = $this->place(
                clinic: $clinic,
                professionals: $professionals,
                rooms: $rooms,
                preferred: $slot,
                client: $clients[($slot + 3) % $clients->count()],
                procedure: $procedure,
                startsAt: $startsAt,
                status: $slot === 2 ? AppointmentStatus::Pending : AppointmentStatus::Confirmed,
            );
            $created += $placed === null ? 0 : 1;
        }

        // Mês corrente: atendimentos concluídos nas semanas anteriores, que é o
        // que o faturamento e as comissões leem.
        $billed = 0;

        for ($back = 1; $back <= 12; $back++) {
            $date = $today->subDays($back * 2);

            if ($date->month !== $today->month) {
                continue;
            }

            $slot = $back % count(self::HOURS);
            $procedure = $procedures[$back % $procedures->count()];

            $appointment = $this->place(
                clinic: $clinic,
                professionals: $professionals,
                rooms: $rooms,
                preferred: $back,
                client: $clients[$back % $clients->count()],
                procedure: $procedure,
                startsAt: $date->setTime(self::HOURS[$slot], 0),
                status: AppointmentStatus::Completed,
            );

            if ($appointment === null) {
                continue;
            }

            app(CommissionService::class)->generateForAppointment($appointment->fresh());
            $billed++;
        }

        for ($day = 1; $day <= 3; $day++) {
            $date = $today->addDays($day);

            foreach (self::HOURS as $slot => $hour) {
                $procedure = $procedures[$slot % $procedures->count()];
                $startsAt = $date->setTime($hour, 0);

                $placed = $this->place(
                    clinic: $clinic,
                    professionals: $professionals,
                    rooms: $rooms,
                    preferred: $slot,
                    client: $clients[(($day - 1) * 3) + $slot],
                    procedure: $procedure,
                    startsAt: $startsAt,
                    status: self::STATUSES[$slot],
                );
                $created += $placed === null ? 0 : 1;
            }
        }

        $this->command->info(sprintf(
            '%d agendamentos (hoje, %s, %s e %s) e %d concluídos no mês, com comissão.',
            $created,
            $today->addDay()->format('d/m'),
            $today->addDays(2)->format('d/m'),
            $today->addDays(3)->format('d/m'),
            $billed,
        ));
    }

    // Os horários das próximas horas andam com o relógio e as execuções anteriores ficam no banco:
    // um horário fixo do dia pode cair em cima de outro. Fica com o primeiro par profissional/sala
    // livre a partir do preferido, e sem par livre o atendimento não entra.
    private function place(
        Clinic $clinic,
        Collection $professionals,
        Collection $rooms,
        int $preferred,
        User $client,
        Procedure $procedure,
        CarbonImmutable $startsAt,
        AppointmentStatus $status,
    ): ?Appointment {
        // O banco guarda em UTC; os horários acima são do relógio da clínica.
        $startsAtUtc = $startsAt->setTimezone('UTC');
        $endsAtUtc = $startsAtUtc->addMinutes($procedure->duration_minutes);

        for ($offset = 0; $offset < $professionals->count(); $offset++) {
            $index = ($preferred + $offset) % $professionals->count();
            $professional = $professionals[$index];
            $room = $rooms[$index % $rooms->count()];

            if ($this->isTaken($professional, $room, $client, $startsAtUtc, $endsAtUtc)) {
                continue;
            }

            return Appointment::updateOrCreate(
                [
                    'clinic_id' => $clinic->id,
                    'professional_id' => $professional->id,
                    'starts_at' => $startsAtUtc,
                ],
                [
                    'client_id' => $client->id,
                    'procedure_id' => $procedure->id,
                    'room_id' => $room->id,
                    'ends_at' => $endsAtUtc,
                    'status' => $status,
                    'price' => $procedure->price,
                ]
            );
        }

        return null;
    }

    // O mesmo atendimento de uma execução anterior (profissional, início e cliente) não ocupa:
    // o updateOrCreate o regrava.
    private function isTaken(User $professional, Room $room, User $client, CarbonImmutable $startsAt, CarbonImmutable $endsAt): bool
    {
        return Appointment::query()
            ->overlapping($startsAt, $endsAt)
            ->whereNotIn('status', AppointmentStatus::valuesFreeingAgenda())
            ->where(fn (Builder $query): Builder => $query->where('professional_id', $professional->id)->orWhere('room_id', $room->id))
            ->whereNot(fn (Builder $query): Builder => $query
                ->where('professional_id', $professional->id)
                ->where('starts_at', $startsAt)
                ->where('client_id', $client->id))
            ->exists();
    }
}
