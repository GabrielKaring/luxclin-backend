<?php

declare(strict_types=1);

use App\Models\Clinic;
use App\Models\User;
use Illuminate\Auth\Passwords\PasswordBroker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Mail\Transport\ResendTransport;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

// ─── Isolamento do transporte de e-mail na suíte ──────────────────────────────

it('resolve um transporte em memória, para que nenhum teste envie e-mail de verdade', function (): void {
    expect(Mail::mailer()->getSymfonyTransport())->toBeInstanceOf(ArrayTransport::class);
});

it('não deixa o provedor de e-mail real virar o mailer padrão da suíte', function (): void {
    expect(config('mail.default'))->toBe('array');
});

// ─── Envio transacional não bloqueia a resposta HTTP ──────────────────────────

it('enfileira o convite de usuário em vez de enviá-lo durante a requisição', function (): void {
    $clinic = Clinic::factory()->create();
    app(PermissionRegistrar::class)->setPermissionsTeamId($clinic->id);
    $admin = User::factory()->create(['clinic_id' => $clinic->id, 'is_active' => true]);
    $admin->assignRole('admin');

    $broker = Mockery::mock(PasswordBroker::class);
    $broker->shouldReceive('createToken')->once()->andReturn('fake-token');
    Password::shouldReceive('broker')->with('invites')->once()->andReturn($broker);

    Queue::fake();

    Passport::actingAs($admin);

    $this->postJson('/api/v1/users', [
        'name' => 'Novo Colaborador',
        'email' => 'novo@luxclin.app.br',
        'role' => 'receptionist',
    ])->assertCreated();

    Queue::assertPushed(SendQueuedNotifications::class);
});

// ─── Caminho de envio de staging/produção continua utilizável ─────────────────

it('resolve o mailer do provedor externo a partir da chave de API configurada', function (): void {
    config(['services.resend.key' => 'chave-de-teste']);
    app('mail.manager')->forgetMailers();

    $transport = Mail::mailer('resend')->getSymfonyTransport();

    expect($transport)->toBeInstanceOf(ResendTransport::class);
});

it('não expõe rota de webhook do provedor de e-mail', function (): void {
    $uris = collect(Route::getRoutes()->getRoutes())->map(fn ($route): string => $route->uri());

    // A rota de reenvio de convite é da aplicação e prova que a tabela de
    // rotas foi carregada - sem ela a asserção seguinte passaria à toa.
    expect($uris)->toContain('api/v1/onboarding/resend')
        ->and($uris)->not->toContain('resend/webhook');
});
