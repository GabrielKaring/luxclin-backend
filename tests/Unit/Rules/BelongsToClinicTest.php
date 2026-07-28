<?php

declare(strict_types=1);

use App\Models\Clinic;
use App\Models\User;
use App\Repositories\Contracts\UserRepositoryInterface;
use App\Rules\BelongsToClinic;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Passport\Passport;

uses(RefreshDatabase::class);

it('BelongsToClinic falha com "Sessão inválida" quando não há usuário autenticado', function (): void {
    $rule = new BelongsToClinic(UserRepositoryInterface::class);

    $message = null;
    $rule->validate('professional_id', fake()->uuid(), function (string $error) use (&$message): void {
        $message = $error;
    });

    expect($message)->toBe('Sessão inválida.');
});

it('BelongsToClinic reprova valor fora do formato uuid sem estourar erro de banco', function (mixed $valor): void {
    $clinic = Clinic::factory()->create();
    Passport::actingAs(User::factory()->create(['clinic_id' => $clinic->id, 'is_active' => true]));

    $rule = new BelongsToClinic(UserRepositoryInterface::class);

    $message = null;
    $rule->validate('professional_ids.0', $valor, function (string $error) use (&$message): void {
        $message = $error;
    });

    expect($message)->not->toBeNull();
})->with([
    'texto solto' => 'abc',
    'uuid truncado' => '11111111-1111-4111-8111',
    'inteiro' => 42,
]);
