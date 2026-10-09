<?php

declare(strict_types=1);

use App\Models\Clinic;
use App\Models\User;
use App\Notifications\ClinicOnboardingNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\PendingCommand;

uses(RefreshDatabase::class);

const CLI_CNPJ = '11222333000181';

beforeEach(function (): void {
    Notification::fake();
});

function provisionCommand(array $arguments = []): PendingCommand
{
    return test()->artisan('clinic:provision', array_merge([
        'name' => 'Clínica Bem Estar',
        'document' => CLI_CNPJ,
        'owner-name' => 'Ana Dona',
        'owner-email' => 'ana@clinica.com',
    ], $arguments));
}

it('provisiona a clínica ponta a ponta', function (): void {
    provisionCommand()->assertSuccessful();

    $clinic = Clinic::query()->where('document', CLI_CNPJ)->first();
    $owner = User::query()->where('email', 'ana@clinica.com')->first();

    expect($clinic)->not->toBeNull()
        ->and($owner->clinic_id)->toBe($clinic->id);

    Notification::assertSentTo($owner, ClinicOnboardingNotification::class);
});

it('informa a clínica, o dono e a URL de convite na saída', function (): void {
    provisionCommand()
        ->expectsOutputToContain('Clínica Bem Estar')
        ->expectsOutputToContain('ana@clinica.com')
        ->expectsOutputToContain('/onboarding?token=')
        ->expectsOutputToContain('enfileirado')
        ->assertSuccessful();
});

it('recusa CNPJ já cadastrado apontando a clínica existente', function (): void {
    provisionCommand()->assertSuccessful();

    provisionCommand(['owner-email' => 'outra@clinica.com'])
        ->expectsOutputToContain('já pertence à clínica Clínica Bem Estar')
        ->assertFailed();
});

it('recusa com mensagem, sem exceção, o CNPJ de clínica removida', function (): void {
    Clinic::factory()->create(['document' => CLI_CNPJ])->delete();

    provisionCommand()
        ->expectsOutputToContain('já pertence à clínica removida')
        ->assertFailed();

    expect(Clinic::query()->withTrashed()->where('document', CLI_CNPJ)->count())->toBe(1)
        ->and(User::query()->where('email', 'ana@clinica.com')->exists())->toBeFalse();
});

it('recusa quando faltam argumentos, dizendo quais', function (): void {
    // Uma asserção só: o helper casa por linha, e duas expectativas sobre a mesma linha não
    // resolvem as duas.
    test()->artisan('clinic:provision', ['name' => 'Só o nome'])
        ->expectsOutputToContain('Faltam argumentos: document, owner-name, owner-email')
        ->assertFailed();
});

it('reenvia o convite pelo CNPJ, invalidando o anterior', function (): void {
    provisionCommand()->assertSuccessful();
    $owner = User::query()->where('email', 'ana@clinica.com')->first();

    test()->artisan('clinic:provision', ['--resend' => '11.222.333/0001-81'])
        ->expectsOutputToContain('/onboarding?token=')
        ->assertSuccessful();

    expect(DB::table('invitation_tokens')->where('user_id', $owner->id)->count())->toBe(1);
    Notification::assertSentToTimes($owner, ClinicOnboardingNotification::class, 2);
});

it('recusa reenvio para CNPJ que não está cadastrado, sem criar clínica', function (): void {
    test()->artisan('clinic:provision', ['--resend' => CLI_CNPJ])
        ->expectsOutputToContain('Nenhuma clínica cadastrada')
        ->assertFailed();

    expect(Clinic::query()->count())->toBe(0);
});
