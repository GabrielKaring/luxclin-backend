<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Enums\Weekday;
use App\Models\Clinic;
use App\Models\Procedure;
use App\Models\Room;
use App\Models\User;
use Pest\Support\HigherOrderTapProxy;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Contexto compartilhado pelos cenários da grade semanal de funcionamento: a
 * clínica com a sua grade recém-semeada, quem opera a recepção e os recursos
 * mínimos que o agendamento exige (cliente, profissional habilitado, sala ativa
 * e procedimento sem equipamento).
 *
 * Fica centralizado porque tanto a validação da criação quanto a grade de slots
 * saem da mesma janela por dia da semana — montar os dois cenários com fixtures
 * separadas já produziu, aqui, dois contextos que divergiam sem motivo.
 */
final class WeeklyScheduleFixtures
{
    /**
     * Popula `clinic`, `receptionist`, `client`, `professional`, `room` e
     * `procedure` no teste. A grade nasce com os sete dias abertos na janela da
     * clínica (`opening_time`/`closing_time`), semeada no evento `created`.
     *
     * @param  array<string, mixed>  $clinicAttrs
     */
    public static function boot(TestCase|HigherOrderTapProxy $test, array $clinicAttrs = [], int $durationMinutes = 60): void
    {
        $test->clinic = Clinic::factory()->create($clinicAttrs);

        app(PermissionRegistrar::class)->setPermissionsTeamId($test->clinic->id);

        $test->receptionist = User::factory()->create(['clinic_id' => $test->clinic->id, 'is_active' => true]);
        $test->receptionist->assignRole('receptionist');

        $test->client = User::factory()->create(['clinic_id' => $test->clinic->id, 'is_active' => true]);
        $test->professional = User::factory()->professional($test->clinic)->create(['is_active' => true]);

        $test->room = Room::factory()->create(['clinic_id' => $test->clinic->id]);

        $test->procedure = Procedure::factory()->create([
            'clinic_id' => $test->clinic->id,
            'duration_minutes' => $durationMinutes,
        ]);

        // Pré-condição do POST /appointments: profissional habilitado ao procedimento.
        $test->procedure->professionals()->attach($test->professional->id);
    }

    /**
     * Corpo `business_hours` do PUT de configurações: os sete dias abertos na
     * janela informada, com os ajustes aplicados por índice de `weekday`.
     *
     * @param  array<int, array<string, mixed>>  $overrides
     * @return list<array<string, mixed>>
     */
    public static function grid(array $overrides = [], string $opening = '08:00', string $closing = '18:00'): array
    {
        $grid = array_map(fn (Weekday $day): array => [
            'weekday' => $day->value,
            'is_open' => true,
            'opening_time' => $opening,
            'closing_time' => $closing,
        ], Weekday::cases());

        foreach ($overrides as $weekday => $override) {
            $grid[$weekday] = array_merge($grid[$weekday], $override);
        }

        return array_values($grid);
    }

    /** Define a janela de um dia atendido da grade. */
    public static function open(Clinic $clinic, Weekday $weekday, string $openingTime, string $closingTime): void
    {
        $clinic->businessHours()
            ->where('weekday', $weekday->value)
            ->update(['is_open' => true, 'opening_time' => $openingTime, 'closing_time' => $closingTime]);
    }

    /** Fecha os dias informados na grade da clínica. */
    public static function close(Clinic $clinic, Weekday ...$weekdays): void
    {
        $clinic->businessHours()
            ->whereIn('weekday', array_map(fn (Weekday $day): int => $day->value, $weekdays))
            ->update(['is_open' => false, 'opening_time' => null, 'closing_time' => null]);
    }

    /**
     * Deixa um dia marcado como atendido, mas sem janela — defeito de dados que
     * a grade não deveria produzir e que o motor de datas precisa denunciar.
     */
    public static function openWithoutWindow(Clinic $clinic, Weekday $weekday): void
    {
        $clinic->businessHours()
            ->where('weekday', $weekday->value)
            ->update(['is_open' => true, 'opening_time' => null, 'closing_time' => null]);
    }

    /** Remove da grade a linha do dia informado, simulando grade incompleta. */
    public static function removeWeekday(Clinic $clinic, Weekday $weekday): void
    {
        $clinic->businessHours()
            ->where('weekday', $weekday->value)
            ->delete();
    }
}
