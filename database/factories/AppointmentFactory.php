<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\Clinic;
use App\Models\Procedure;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Appointment>
 */
class AppointmentFactory extends Factory
{
    protected $model = Appointment::class;

    /**
     * Âncora fixa e distante: o banco proíbe agendamentos sobrepostos para o
     * mesmo profissional (constraint de exclusão), e horários sorteados colidem
     * por acaso quando vários registros são criados em sequência. Data no
     * passado remoto para não esbarrar nos horários que os testes fixam à mão.
     */
    private const SLOT_ANCHOR = '2015-03-02 08:00:00';

    private static int $slot = 0;

    /**
     * Devolve os slots ao início — evita que o horário padrão de um teste
     * dependa de quantos agendamentos os testes anteriores criaram.
     */
    public static function resetSlots(): void
    {
        self::$slot = 0;
    }

    public function definition(): array
    {
        $startsAt = CarbonImmutable::parse(self::SLOT_ANCHOR)->addHours(self::$slot++)->toDateTime();

        return [
            'clinic_id' => Clinic::factory(),
            'client_id' => User::factory(),
            'professional_id' => User::factory(),
            'procedure_id' => Procedure::factory(),
            'starts_at' => $startsAt,
            'ends_at' => (clone $startsAt)->modify('+1 hour'),
            'status' => AppointmentStatus::Pending,
            'price' => fake()->randomFloat(2, 50, 500),
            'notes' => null,
            'cancelled_at' => null,
        ];
    }
}
