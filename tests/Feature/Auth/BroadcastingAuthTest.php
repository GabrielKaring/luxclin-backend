<?php

declare(strict_types=1);

use App\Enums\OnboardingStep;
use App\Models\Clinic;
use App\Models\ClinicSubscription;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Broadcast;
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

const BROADCASTING_AUTH_URL = '/api/v1/broadcasting/auth';

const BROADCASTING_AUTH_KEY = 'app-key';

const BROADCASTING_AUTH_SECRET = 'app-secret';

const BROADCASTING_AUTH_SOCKET = '123456.7890123';

function broadcastingAuthMember(Clinic $clinic, string $role): User
{
    app(PermissionRegistrar::class)->setPermissionsTeamId($clinic->id);

    $user = User::factory()->create(['clinic_id' => $clinic->id, 'is_active' => true]);
    $user->assignRole($role);

    return $user;
}

function broadcastingAuthSignature(string $channel): string
{
    return BROADCASTING_AUTH_KEY.':'.hash_hmac('sha256', BROADCASTING_AUTH_SOCKET.':'.$channel, BROADCASTING_AUTH_SECRET);
}

beforeEach(function (): void {
    $bootChannels = Broadcast::connection()->getChannels();

    config([
        'broadcasting.default' => 'reverb',
        'broadcasting.connections.reverb.key' => BROADCASTING_AUTH_KEY,
        'broadcasting.connections.reverb.secret' => BROADCASTING_AUTH_SECRET,
        'broadcasting.connections.reverb.app_id' => 'luxclin',
    ]);
    Broadcast::purge('reverb');

    foreach ($bootChannels as $pattern => $callback) {
        Broadcast::connection('reverb')->channel($pattern, $callback);
    }

    $this->clinic = Clinic::factory()->create();
    $this->owner = broadcastingAuthMember($this->clinic, 'owner');
});

it('assina o canal privado do próprio usuário com a assinatura do protocolo Pusher', function (): void {
    Passport::actingAs($this->owner);
    $channel = "private-users.{$this->owner->id}";

    $this->postJson(BROADCASTING_AUTH_URL, ['socket_id' => BROADCASTING_AUTH_SOCKET, 'channel_name' => $channel])
        ->assertOk()
        ->assertExactJson(['auth' => broadcastingAuthSignature($channel)]);
});

it('recusa com 403 o canal de outro usuário, da mesma clínica ou de outra', function (Closure $channelOf): void {
    Passport::actingAs($this->owner);

    $this->postJson(BROADCASTING_AUTH_URL, ['socket_id' => BROADCASTING_AUTH_SOCKET, 'channel_name' => $channelOf($this->clinic)])
        ->assertForbidden()
        ->assertJsonPath('code', 'FORBIDDEN')
        ->assertJsonMissingPath('auth');
})->with([
    'colega da mesma clínica' => [fn (Clinic $clinic): string => 'private-users.'.broadcastingAuthMember($clinic, 'admin')->id],
    'usuário de outra clínica' => [fn (): string => 'private-users.'.broadcastingAuthMember(Clinic::factory()->create(), 'owner')->id],
]);

it('recusa com 422 o pedido sem socket_id válido ou sem channel_name', function (array $payload, string $field): void {
    Passport::actingAs($this->owner);

    $this->postJson(BROADCASTING_AUTH_URL, [
        'socket_id' => BROADCASTING_AUTH_SOCKET,
        'channel_name' => "private-users.{$this->owner->id}",
        ...$payload,
    ])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonValidationErrors($field, 'details');
})->with([
    'socket_id ausente' => [['socket_id' => null], 'socket_id'],
    'socket_id sem o ponto' => [['socket_id' => '1234567890123'], 'socket_id'],
    'socket_id com texto' => [['socket_id' => '123456.789abc'], 'socket_id'],
    'channel_name ausente' => [['channel_name' => null], 'channel_name'],
]);

it('recusa com 422 o próprio canal fora do formato privado simples', function (string $prefix): void {
    Passport::actingAs($this->owner);

    $this->postJson(BROADCASTING_AUTH_URL, ['socket_id' => BROADCASTING_AUTH_SOCKET, 'channel_name' => "{$prefix}users.{$this->owner->id}"])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonValidationErrors('channel_name', 'details')
        ->assertJsonMissingPath('auth');
})->with([
    'criptografado' => ['private-encrypted-'],
    'de presença' => ['presence-'],
    'sem prefixo' => [''],
]);

it('assina o próprio canal mesmo com a clínica bloqueada, o teste vencido ou o cadastro inicial incompleto', function (Closure $makeClinic): void {
    $owner = broadcastingAuthMember($makeClinic(), 'owner');
    Passport::actingAs($owner);
    $channel = "private-users.{$owner->id}";

    $this->postJson(BROADCASTING_AUTH_URL, ['socket_id' => BROADCASTING_AUTH_SOCKET, 'channel_name' => $channel])
        ->assertOk()
        ->assertExactJson(['auth' => broadcastingAuthSignature($channel)]);
})->with([
    'bloqueada' => [fn (): Clinic => tap(Clinic::factory()->create(), fn (Clinic $clinic) => ClinicSubscription::factory()->until(now()->subDays(60))->create(['clinic_id' => $clinic->id]))],
    'com o teste vencido' => [fn (): Clinic => Clinic::factory()->trialExpired()->create()],
    'com o cadastro incompleto' => [fn (): Clinic => Clinic::factory()->create(['onboarding_step' => OnboardingStep::Preferences])],
]);
