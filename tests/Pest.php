<?php

declare(strict_types=1);

use App\Models\Clinic;
use App\Models\User;
use App\Notifications\ClinicNoticeNotification;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Configuração do Pest PHP - Luxclin
|--------------------------------------------------------------------------
|
| Aqui definimos o TestCase base para cada suite de testes.
| Todos os testes de Feature e Unit herdam as configurações desta instância.
|
*/

uses(TestCase::class)->in('Feature', 'Unit');

/**
 * Payload mínimo válido de procedimento, com os campos extras mesclados.
 *
 * @param  array<string, mixed>  $extra
 * @return array<string, mixed>
 */
function procedurePayload(array $extra = []): array
{
    return array_merge([
        'name' => 'Limpeza de Pele',
        'duration_minutes' => 60,
        'price' => 150.00,
        'commission_type' => 'percentage',
        'commission_value' => 20,
    ], $extra);
}

function propensityMember(string $role): User
{
    $clinic = Clinic::factory()->create();
    app(PermissionRegistrar::class)->setPermissionsTeamId($clinic->id);

    $user = User::factory()->create(['clinic_id' => $clinic->id, 'is_active' => true]);
    $user->assignRole($role);

    return $user;
}

function captureLogLines(): Closure
{
    $lines = [];

    Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$lines): void {
        $lines[] = $event->message.' '.json_encode(Arr::except($event->context, 'exception')).' '.($event->context['exception'] ?? '');
    });

    return function () use (&$lines): string {
        return implode("\n", $lines);
    };
}

function clinicNoticeText(ClinicNoticeNotification $notification): string
{
    $mail = $notification->toMail();

    return implode("\n", [$mail->subject, ...$mail->introLines, ...$mail->outroLines]);
}

function clinicNoticesSentTo(User $user): array
{
    $counts = [];

    foreach (Notification::sentNotifications()[User::class][(string) $user->getKey()] ?? [] as $class => $sent) {
        if (is_subclass_of($class, ClinicNoticeNotification::class)) {
            $counts[class_basename($class)] = count($sent);
        }
    }

    ksort($counts);

    return $counts;
}
