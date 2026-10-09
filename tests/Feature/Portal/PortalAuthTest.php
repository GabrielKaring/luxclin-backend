<?php

declare(strict_types=1);

use App\Jobs\ProcessPortalRegistration;
use App\Models\Clinic;
use App\Models\PortalRegistrationIntent;
use App\Models\UndeliverableAddress;
use App\Models\User;
use App\Notifications\PortalRegistrationAccountExistsNotification;
use App\Notifications\PortalRegistrationConfirmationNotification;
use App\Services\Auth\PortalRegistrationService;
use App\Services\Mail\Contracts\MxResolverInterface;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

const PORTAL_REGISTER_ENDPOINT = '/api/v1/portal/register';

const PORTAL_REGISTER_ACCEPTED_BODY = ['data' => ['message' => 'Enviamos um e-mail para você confirmar o cadastro.']];

function portalRegisterPayload(array $overrides = []): array
{
    return array_merge([
        'name' => 'Maria Paciente',
        'email' => 'maria.paciente@email.com.br',
        'cpf' => '529.982.247-25',
        'phone' => '(48) 99999-0001',
        'clinic_id' => test()->clinic->id,
    ], $overrides);
}

/**
 * @return list<string>
 */
function portalConfirmationLinksSentTo(string $address): array
{
    $links = [];

    Notification::assertSentOnDemand(
        PortalRegistrationConfirmationNotification::class,
        function (PortalRegistrationConfirmationNotification $notification, array $channels, AnonymousNotifiable $notifiable) use ($address, &$links): bool {
            if (($notifiable->routes['mail'] ?? null) !== $address) {
                return false;
            }

            $links[] = (string) $notification->toMail()->actionUrl;

            return true;
        },
    );

    return $links;
}

function portalTokenOf(string $link): string
{
    parse_str((string) parse_url($link, PHP_URL_QUERY), $query);

    return (string) ($query['token'] ?? '');
}

beforeEach(function (): void {
    Carbon::setTestNow('2026-10-09 12:00:00');
    config(['app.frontend_url' => 'https://app.luxclin.app.br']);
    Notification::fake();

    $this->clinic = Clinic::factory()->create(['name' => 'Clínica Bela Pele']);
});

describe('resposta cega', function (): void {
    it('responde igual, com status, corpo e cabeçalhos idênticos, a endereço inédito e a endereço de conta ativa, desativada ou removida, sem criar usuário', function (): void {
        User::factory()->create(['email' => 'ativa@email.com.br']);
        User::factory()->create(['email' => 'desativada@email.com.br', 'is_active' => false]);
        User::factory()->create(['email' => 'removida@email.com.br'])->delete();
        $usuariosAntes = User::query()->withTrashed()->count();

        $respostas = [];

        foreach (['inedito@email.com.br', 'Ativa@Email.com.br', 'desativada@email.com.br', 'removida@email.com.br'] as $i => $email) {
            $resposta = $this->postJson(PORTAL_REGISTER_ENDPOINT, portalRegisterPayload(['email' => $email]), ['REMOTE_ADDR' => '198.51.100.'.($i + 1)]);
            $respostas[] = [$resposta->status(), $resposta->json(), Arr::except($resposta->headers->all(), ['date'])];
        }

        expect($respostas[0][0])->toBe(202)
            ->and($respostas[0][1])->toBe(PORTAL_REGISTER_ACCEPTED_BODY)
            ->and($respostas)->each->toBe($respostas[0])
            ->and(User::query()->withTrashed()->count())->toBe($usuariosAntes)
            ->and(PortalRegistrationIntent::query()->pluck('email')->all())->toBe(['inedito@email.com.br']);

        Notification::assertSentOnDemandTimes(PortalRegistrationConfirmationNotification::class, 1);
        expect(portalConfirmationLinksSentTo('inedito@email.com.br'))->toHaveCount(1);

        Notification::assertSentOnDemandTimes(PortalRegistrationAccountExistsNotification::class, 3);

        foreach (['ativa@email.com.br', 'desativada@email.com.br', 'removida@email.com.br'] as $destino) {
            Notification::assertSentOnDemand(
                PortalRegistrationAccountExistsNotification::class,
                fn (PortalRegistrationAccountExistsNotification $notification, array $channels, AnonymousNotifiable $notifiable): bool => ($notifiable->routes['mail'] ?? null) === $destino,
            );
        }
    });

    it('aponta o aviso de conta existente para a entrada e a recuperação de senha, sem repetir nada do formulário', function (): void {
        User::factory()->create(['email' => 'ja.cliente@email.com.br']);
        $clinicaIsca = Clinic::factory()->create(['name' => 'Clínica Isca Phishing']);

        $this->postJson(PORTAL_REGISTER_ENDPOINT, portalRegisterPayload([
            'email' => 'ja.cliente@email.com.br',
            'name' => 'Fulano Impostor',
            'cpf' => '987.654.321-00',
            'phone' => '(48) 98888-7777',
            'clinic_id' => $clinicaIsca->id,
        ]))->assertStatus(202);

        Notification::assertSentOnDemand(
            PortalRegistrationAccountExistsNotification::class,
            function (PortalRegistrationAccountExistsNotification $notification): bool {
                $mail = $notification->toMail();
                $html = (string) $mail->render();

                expect((string) $mail->actionUrl)->toBe('https://app.luxclin.app.br/login')
                    ->and($html)->toContain('href="https://app.luxclin.app.br/forgot-password"');

                foreach (['Fulano Impostor', 'Impostor', '987.654.321-00', '98765432100', '98888-7777', 'Isca Phishing'] as $doFormulario) {
                    expect($html)->not->toContain($doFormulario);
                }

                return true;
            },
        );
    });

    it('não envia e-mail algum ao endereço devolvido pelo provedor, tenha ele conta ou não', function (bool $temConta): void {
        if ($temConta) {
            User::factory()->create(['email' => 'devolvido@email.com.br']);
        }

        UndeliverableAddress::factory()->create(['address' => 'devolvido@email.com.br']);

        $this->postJson(PORTAL_REGISTER_ENDPOINT, portalRegisterPayload(['email' => 'devolvido@email.com.br']))
            ->assertStatus(202)
            ->assertExactJson(PORTAL_REGISTER_ACCEPTED_BODY);

        Notification::assertNothingSent();
    })->with([
        'endereço sem conta' => [false],
        'endereço com conta' => [true],
    ]);
});

describe('intenção de cadastro', function (): void {
    it('grava a intenção com e-mail normalizado e CPF em dígitos, ignora a senha enviada e manda ao frontend um token de 64 caracteres cujo sha256 é o que fica no banco', function (): void {
        $this->postJson(PORTAL_REGISTER_ENDPOINT, portalRegisterPayload([
            'email' => ' Maria.Paciente@Email.COM.br ',
            'password' => '123',
            'password_confirmation' => 'outra',
        ]))
            ->assertStatus(202)
            ->assertExactJson(PORTAL_REGISTER_ACCEPTED_BODY);

        $intent = PortalRegistrationIntent::query()->sole();

        expect($intent->clinic_id)->toBe($this->clinic->id)
            ->and($intent->name)->toBe('Maria Paciente')
            ->and($intent->email)->toBe('maria.paciente@email.com.br')
            ->and($intent->cpf)->toBe('52998224725')
            ->and($intent->phone)->toBe('(48) 99999-0001')
            ->and($intent->expires_at->toDateTimeString())->toBe('2026-10-11 12:00:00');

        $links = portalConfirmationLinksSentTo('maria.paciente@email.com.br');

        expect($links)->toHaveCount(1)
            ->and($links[0])->toMatch('#^https://app\.luxclin\.app\.br/register/patient/confirm\?token=[A-Za-z0-9]{64}$#');

        $token = portalTokenOf($links[0]);

        expect($intent->token_hash)->toBe(hash('sha256', $token))
            ->and($intent->getAttributes())->not->toContain($token);
    });

    it('substitui a intenção pendente do mesmo endereço na mesma clínica, com dados, prazo e token novos', function (): void {
        $this->postJson(PORTAL_REGISTER_ENDPOINT, portalRegisterPayload(['name' => 'Nome Antigo']))->assertStatus(202);

        $this->travelTo(Carbon::parse('2026-10-09 18:00:00'));

        $this->postJson(PORTAL_REGISTER_ENDPOINT, portalRegisterPayload([
            'name' => 'Nome Novo',
            'email' => 'Maria.Paciente@Email.com.br',
        ]))->assertStatus(202);

        [$linkAntigo, $linkNovo] = portalConfirmationLinksSentTo('maria.paciente@email.com.br');
        $intent = PortalRegistrationIntent::query()->sole();

        expect($intent->name)->toBe('Nome Novo')
            ->and($intent->expires_at->toDateTimeString())->toBe('2026-10-11 18:00:00')
            ->and($intent->token_hash)->toBe(hash('sha256', portalTokenOf($linkNovo)))
            ->and($intent->token_hash)->not->toBe(hash('sha256', portalTokenOf($linkAntigo)));
    });

    it('grava intenção própria para o mesmo endereço em outra clínica, sem tocar a da primeira', function (): void {
        $outraClinica = Clinic::factory()->create();

        $this->postJson(PORTAL_REGISTER_ENDPOINT, portalRegisterPayload(['name' => 'Na Primeira']))->assertStatus(202);
        $this->postJson(PORTAL_REGISTER_ENDPOINT, portalRegisterPayload(['name' => 'Na Segunda', 'clinic_id' => $outraClinica->id]))->assertStatus(202);

        expect(PortalRegistrationIntent::query()->orderBy('name')->pluck('clinic_id', 'name')->all())->toBe([
            'Na Primeira' => $this->clinic->id,
            'Na Segunda' => $outraClinica->id,
        ]);
    });
});

describe('recusa da requisição', function (): void {
    it('recusa com 422 sem gravar intenção nem enviar e-mail', function (Closure $overrides, string $campo, ?string $mensagem): void {
        $resposta = $this->postJson(PORTAL_REGISTER_ENDPOINT, portalRegisterPayload($overrides()))
            ->assertUnprocessable()
            ->assertJsonPath('code', 'VALIDATION_ERROR')
            ->assertJsonValidationErrors($campo, 'details');

        if ($mensagem !== null) {
            $resposta->assertJsonPath("details.{$campo}.0", $mensagem);
        }

        expect(PortalRegistrationIntent::query()->count())->toBe(0);
        Notification::assertNothingSent();
    })->with([
        'nome ausente' => [fn (): array => ['name' => null], 'name', null],
        'e-mail sem formato' => [fn (): array => ['email' => 'maria-sem-arroba'], 'email', null],
        'domínio sem servidor de e-mail' => [function (): array {
            app(MxResolverInterface::class)->withoutMx('semmx.app.br');

            return ['email' => 'paciente@semmx.app.br'];
        }, 'email', 'O domínio semmx.app.br não recebe e-mail. Confira se o endereço está escrito corretamente.'],
        'CPF com dígito verificador errado' => [fn (): array => ['cpf' => '529.982.247-24'], 'cpf', null],
        'telefone acima de 20 caracteres' => [fn (): array => ['phone' => str_repeat('9', 21)], 'phone', null],
        'clínica malformada' => [fn (): array => ['clinic_id' => 'nao-e-um-uuid'], 'clinic_id', null],
        'clínica inexistente' => [fn (): array => ['clinic_id' => (string) Str::uuid()], 'clinic_id', 'A clínica informada não existe.'],
        'clínica removida' => [function (): array {
            $removida = Clinic::factory()->create();
            $removida->delete();

            return ['clinic_id' => $removida->id];
        }, 'clinic_id', 'A clínica informada não existe.'],
    ]);

    it('conta o teto por hora do endereço através de origens e grafias diferentes, igual para endereço com e sem conta', function (string $endereco): void {
        User::factory()->create(['email' => 'ja.cliente@email.com.br']);
        $respostas = [];

        foreach ([$endereco, strtoupper($endereco), '  '.ucfirst($endereco).'  ', $endereco] as $i => $grafia) {
            $resposta = $this->postJson(PORTAL_REGISTER_ENDPOINT, portalRegisterPayload(['email' => $grafia]), ['REMOTE_ADDR' => '203.0.113.'.($i + 1)]);
            $respostas[] = [$resposta->status(), $resposta->json('code')];
        }

        expect($respostas)->toBe([[202, null], [202, null], [202, null], [429, 'TOO_MANY_REQUESTS']]);
    })->with([
        'endereço sem conta' => ['maria.paciente@email.com.br'],
        'endereço com conta' => ['ja.cliente@email.com.br'],
    ]);
});

describe('processamento na fila', function (): void {
    beforeEach(function (): void {
        Queue::fake();
        User::factory()->create(['email' => 'ja.cliente@email.com.br']);
    });

    it('na requisição só enfileira o processamento cifrado, sem consultar a conta, gravar intenção nem enviar e-mail', function (string $email): void {
        $this->postJson(PORTAL_REGISTER_ENDPOINT, portalRegisterPayload(['email' => $email]))->assertStatus(202);

        Queue::assertPushed(
            ProcessPortalRegistration::class,
            fn (ProcessPortalRegistration $job): bool => $job instanceof ShouldBeEncrypted
                && $job->email === $email
                && $job->clinicId === $this->clinic->id,
        );
        Queue::assertCount(1);
        expect(PortalRegistrationIntent::query()->count())->toBe(0);
        Notification::assertNothingSent();
    })->with([
        'endereço inédito' => ['maria.paciente@email.com.br'],
        'endereço com conta' => ['ja.cliente@email.com.br'],
    ]);

    it('descarta o processamento sem gravar nem enviar e-mail quando a clínica foi removida antes de o job rodar', function (): void {
        $this->postJson(PORTAL_REGISTER_ENDPOINT, portalRegisterPayload())->assertStatus(202);

        $this->clinic->delete();

        Queue::pushed(ProcessPortalRegistration::class)->sole()->handle(app(PortalRegistrationService::class));

        expect(PortalRegistrationIntent::query()->count())->toBe(0);
        Notification::assertNothingSent();
    });
});
