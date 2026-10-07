<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Models\Clinic;
use App\Models\Procedure;
use App\Models\Room;
use App\Models\User;
use Pest\Support\HigherOrderTapProxy;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Contexto mínimo compartilhado pelos testes do portal do cliente: clínica,
 * cliente autenticável, profissional habilitado, procedimento disponível
 * online e uma sala ativa.
 *
 * Fica centralizado porque o vínculo procedimento↔profissional é pré-requisito
 * de qualquer agendamento pelo portal — sem ele o serviço recusa com 422 antes
 * de chegar à regra que o cenário quer exercitar.
 */
final class PortalFixtures
{
    /**
     * Popula `clinic`, `client`, `professional`, `procedure` e `room` no teste, com o
     * profissional já habilitado ao procedimento.
     *
     * @param  array<string, mixed>  $clinicAttrs
     */
    public static function boot(TestCase|HigherOrderTapProxy $test, array $clinicAttrs = [], int $durationMinutes = 60): void
    {
        $test->clinic = Clinic::factory()->create($clinicAttrs);

        app(PermissionRegistrar::class)->setPermissionsTeamId($test->clinic->id);

        $test->client = User::factory()->create(['clinic_id' => $test->clinic->id, 'is_active' => true]);
        $test->client->assignRole('client');

        $test->professional = User::factory()->create(['clinic_id' => $test->clinic->id, 'is_active' => true]);
        $test->professional->assignRole('professional');

        $test->procedure = Procedure::factory()->create([
            'clinic_id' => $test->clinic->id,
            'duration_minutes' => $durationMinutes,
            'equipment_id' => null,
            'available_online' => true,
        ]);

        self::enableProfessional($test->procedure, $test->professional);

        $test->room = Room::factory()->create(['clinic_id' => $test->clinic->id]);
    }

    /**
     * Habilita o profissional a realizar o procedimento.
     */
    public static function enableProfessional(Procedure $procedure, User $professional): void
    {
        $procedure->professionals()->syncWithoutDetaching([$professional->id]);
    }
}
