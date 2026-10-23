<?php

declare(strict_types=1);

use App\Models\Clinic;
use App\Models\ClinicSubscription;
use App\Models\User;
use App\Notifications\ClinicOnboardingNotification;
use App\Repositories\Contracts\ClinicRepositoryInterface;
use App\Repositories\Eloquent\ClinicRepository;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\PendingCommand;

uses(RefreshDatabase::class);

const CLI_CNPJ = '11222333000181';
const CLI_MANUAL_GRANT = ['--plan' => 'profissional', '--indefinite' => true];

beforeEach(function (): void {
    Notification::fake();
});

function provisionCommand(array $arguments = [], array $grant = CLI_MANUAL_GRANT): PendingCommand
{
    return test()->artisan('clinic:provision', array_merge([
        'name' => 'Clínica Bem Estar',
        'document' => CLI_CNPJ,
        'owner-name' => 'Ana Dona',
        'owner-email' => 'ana@clinica.com',
    ], $grant, $arguments));
}

function clinicRepositoryLosingTheDocumentRace(): ClinicRepository
{
    // Reproduz o efeito da corrida, não a corrida: a clínica concorrente entra na mesma transação, logo antes
    // do insert, e o rollback a leva junto; na corrida real ela vem de outra conexão e continua gravada.
    return new class extends ClinicRepository
    {
        public function create(array $data): Clinic
        {
            parent::create([...$data, 'name' => 'Clínica Concorrente']);

            return parent::create($data);
        }
    };
}

it('provisiona a clínica ponta a ponta', function (): void {
    provisionCommand()->assertSuccessful();

    $clinic = Clinic::query()->where('document', CLI_CNPJ)->first();
    $owner = User::query()->where('email', 'ana@clinica.com')->first();

    expect($clinic)->not->toBeNull()
        ->and($owner->clinic_id)->toBe($clinic->id)
        ->and(DB::table('professional_profiles')->where('user_id', $owner->id)->get(['clinic_id', 'job_title', 'council_registration'])->map(fn (object $row): array => (array) $row)->all())
        ->toBe([['clinic_id' => $clinic->id, 'job_title' => null, 'council_registration' => null]]);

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

it('recusa provisionar a clínica ativa sem assinatura manual válida, sem deixar clínica, dono nem convite', function (array $grant): void {
    provisionCommand(grant: $grant)->assertFailed();

    expect(Clinic::query()->withTrashed()->count())->toBe(0)
        ->and(User::query()->where('email', 'ana@clinica.com')->exists())->toBeFalse()
        ->and(ClinicSubscription::query()->count())->toBe(0);
    Notification::assertNothingSent();
})->with([
    'sem o plano' => [['--indefinite' => true]],
    'com prazo que já passou' => [['--plan' => 'profissional', '--until' => '2020-01-31']],
]);

it('termina dizendo que outra criação usou o CNPJ, sem deixar nada criado, quando ele é gravado entre a conferência e o insert', function (): void {
    app()->instance(ClinicRepositoryInterface::class, clinicRepositoryLosingTheDocumentRace());

    provisionCommand()
        ->expectsOutputToContain('foi usado por outra criação ao mesmo tempo. Nada foi criado')
        ->assertFailed();

    expect(Clinic::query()->withTrashed()->count())->toBe(0)
        ->and(User::query()->where('email', 'ana@clinica.com')->exists())->toBeFalse();
    Notification::assertNothingSent();
});

it('deixa propagar o erro de banco que não é de concorrência, em vez de anunciá-lo como conflito, sem deixar nada criado', function (): void {
    expect(fn () => provisionCommand(['name' => str_repeat('C', 256)])->run())
        ->toThrow(fn (QueryException $e) => expect($e->getCode())->toBe('22001'));

    expect(Clinic::query()->withTrashed()->count())->toBe(0)
        ->and(User::query()->where('email', 'ana@clinica.com')->exists())->toBeFalse();
    Notification::assertNothingSent();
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
