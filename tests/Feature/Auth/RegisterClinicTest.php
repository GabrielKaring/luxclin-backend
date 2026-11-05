<?php

declare(strict_types=1);

use App\Jobs\ProcessClinicRegistration;
use App\Models\Clinic;
use App\Models\ClinicRegistrationIntent;
use App\Models\UndeliverableAddress;
use App\Models\User;
use App\Notifications\ClinicRegistrationAccountExistsNotification;
use App\Notifications\ClinicRegistrationConfirmationNotification;
use App\Services\Clinic\ClinicRegistrationService;
use App\Services\Mail\Contracts\MxResolverInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Tests\Support\PassportProxyClient;

uses(RefreshDatabase::class);

const REGISTER_CLINIC_URL = '/api/v1/auth/register-clinic';

function registerClinicPayload(array $overrides = []): array
{
    return array_merge([
        'clinic_name' => 'Clínica Bela Pele',
        'owner_name' => 'Maria Souza',
        'email' => 'maria.souza@clinicabelapele.app.br',
        'terms_accepted' => true,
    ], $overrides);
}

/**
 * @return list<string>
 */
function registerClinicLinksSentTo(string $address): array
{
    $links = [];

    Notification::assertSentOnDemand(
        ClinicRegistrationConfirmationNotification::class,
        function (ClinicRegistrationConfirmationNotification $notification, array $channels, AnonymousNotifiable $notifiable) use ($address, &$links): bool {
            if (($notifiable->routes['mail'] ?? null) !== $address) {
                return false;
            }

            $links[] = (string) $notification->toMail()->actionUrl;

            return true;
        },
    );

    return $links;
}

function registerClinicMailHtmlFor(string $clinicName): string
{
    test()->postJson(REGISTER_CLINIC_URL, registerClinicPayload(['clinic_name' => $clinicName]))->assertStatus(202);

    $html = '';

    Notification::assertSentOnDemand(
        ClinicRegistrationConfirmationNotification::class,
        function (ClinicRegistrationConfirmationNotification $notification) use (&$html): bool {
            $html = (string) $notification->toMail()->render();

            return true;
        },
    );

    return $html;
}

function registerClinicTokenOf(string $link): string
{
    parse_str((string) parse_url($link, PHP_URL_QUERY), $query);

    return (string) ($query['token'] ?? '');
}

beforeEach(function (): void {
    Carbon::setTestNow('2026-10-09 12:00:00');
    config(['app.frontend_url' => 'https://app.luxclin.app.br']);
    Notification::fake();
});

it('aceita o cadastro público sem autenticação e grava a intenção com e-mail normalizado e o aceite com data, versão vigente e IP', function (): void {
    config(['legal.terms_version' => '2026-10-01']);

    $this->postJson(REGISTER_CLINIC_URL, registerClinicPayload([
        'email' => 'Maria.Souza@ClinicaBelaPele.App.Br',
        'terms_version' => 'versao-adulterada-pelo-cliente',
    ]), ['REMOTE_ADDR' => '203.0.113.7'])
        ->assertStatus(202)
        ->assertExactJson(['data' => ['message' => 'Enviamos um e-mail para você confirmar o cadastro.']]);

    $intent = ClinicRegistrationIntent::query()->sole();

    expect($intent->clinic_name)->toBe('Clínica Bela Pele')
        ->and($intent->owner_name)->toBe('Maria Souza')
        ->and($intent->email)->toBe('maria.souza@clinicabelapele.app.br')
        ->and($intent->terms_version)->toBe('2026-10-01')
        ->and($intent->terms_accepted_ip)->toBe('203.0.113.7')
        ->and($intent->terms_accepted_at->toDateTimeString())->toBe('2026-10-09 12:00:00');
});

it('não cria clínica, usuário nem papel ao registrar a intenção de cadastro', function (): void {
    $clinicasAntes = Clinic::query()->count();
    $usuariosAntes = User::query()->withTrashed()->count();
    $papeisAntes = DB::table('roles')->count();
    $vinculosAntes = DB::table('model_has_roles')->count();

    $this->postJson(REGISTER_CLINIC_URL, registerClinicPayload())->assertStatus(202);

    expect(Clinic::query()->count())->toBe($clinicasAntes)
        ->and(User::query()->withTrashed()->count())->toBe($usuariosAntes)
        ->and(DB::table('roles')->count())->toBe($papeisAntes)
        ->and(DB::table('model_has_roles')->count())->toBe($vinculosAntes);
});

it('envia o link de confirmação ao endereço normalizado, com token de 64 caracteres, e guarda no banco apenas o sha256 dele', function (): void {
    $this->postJson(REGISTER_CLINIC_URL, registerClinicPayload(['email' => 'Owner@ClinicaNova.App.Br']))
        ->assertStatus(202);

    $links = registerClinicLinksSentTo('owner@clinicanova.app.br');

    expect($links)->toHaveCount(1);

    $token = registerClinicTokenOf($links[0]);

    expect($token)->toHaveLength(64);

    $intent = ClinicRegistrationIntent::query()->sole();

    expect($intent->token_hash)->toBe(hash('sha256', $token))
        ->and($intent->getAttributes())->not->toContain($token);
});

it('leva o link à tela de onboarding do frontend com o token e escreve no e-mail o mesmo prazo gravado na intenção', function (): void {
    config(['auth.registration_intent_expire_hours' => 36]);

    $this->postJson(REGISTER_CLINIC_URL, registerClinicPayload())->assertStatus(202);

    Notification::assertSentOnDemand(
        ClinicRegistrationConfirmationNotification::class,
        function (ClinicRegistrationConfirmationNotification $notification): bool {
            $mail = $notification->toMail();

            expect((string) $mail->actionUrl)->toMatch('#^https://app\.luxclin\.app\.br/onboarding\?token=[A-Za-z0-9]{64}$#')
                ->and($mail->viewData['highlightHeading'])->toContain('O link expira em 36 horas.');

            return true;
        },
    );

    expect(ClinicRegistrationIntent::query()->sole()->expires_at->toDateTimeString())->toBe('2026-10-11 00:00:00');
});

it('aceita o cadastro e grava a intenção sem enviar e-mail quando o endereço foi devolvido pelo provedor', function (): void {
    UndeliverableAddress::factory()->create(['address' => 'devolvido@clinicanova.app.br']);

    $this->postJson(REGISTER_CLINIC_URL, registerClinicPayload(['email' => 'devolvido@clinicanova.app.br']))
        ->assertStatus(202)
        ->assertExactJson(['data' => ['message' => 'Enviamos um e-mail para você confirmar o cadastro.']]);

    expect(ClinicRegistrationIntent::query()->sole()->email)->toBe('devolvido@clinicanova.app.br');
    Notification::assertNothingSent();
});

it('recusa o cadastro sem o aceite dos termos', function (mixed $aceite, string $mensagem): void {
    $payload = registerClinicPayload();
    $payload['terms_accepted'] = $aceite;

    if ($aceite === null) {
        unset($payload['terms_accepted']);
    }

    $this->postJson(REGISTER_CLINIC_URL, $payload)
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonPath('details.terms_accepted', [$mensagem]);

    expect(ClinicRegistrationIntent::query()->count())->toBe(0);
    Notification::assertNothingSent();
})->with([
    'recusado explicitamente' => [false, 'O campo aceite dos termos de uso deve ser aceito.'],
    'ausente do payload' => [null, 'O campo aceite dos termos de uso é obrigatório.'],
]);

it('recusa e-mail que não recebe mensagem', function (string $email, string $mensagem): void {
    app(MxResolverInterface::class)->withoutMx('semmx.app.br');

    $this->postJson(REGISTER_CLINIC_URL, registerClinicPayload(['email' => $email]))
        ->assertUnprocessable()
        ->assertJsonPath('details.email', [$mensagem]);

    expect(ClinicRegistrationIntent::query()->count())->toBe(0);
    Notification::assertNothingSent();
})->with([
    'formato inválido' => ['maria.souza-sem-arroba', 'Informe um e-mail válido.'],
    'domínio reservado por RFC' => ['maria@clinica.test', 'O domínio clinica.test é reservado por padrão e não recebe e-mail. Use um endereço real.'],
    'domínio sem servidor de e-mail' => ['maria@semmx.app.br', 'O domínio semmx.app.br não recebe e-mail. Confira se o endereço está escrito corretamente.'],
]);

it('recusa nome acima do limite de 255 caracteres', function (string $campo, string $mensagem): void {
    $this->postJson(REGISTER_CLINIC_URL, registerClinicPayload([$campo => str_repeat('a', 256)]))
        ->assertUnprocessable()
        ->assertJsonPath("details.{$campo}", [$mensagem]);

    expect(ClinicRegistrationIntent::query()->count())->toBe(0);
})->with([
    'nome da clínica' => ['clinic_name', 'O campo nome da clínica não pode ter mais de 255 caracteres.'],
    'nome do responsável' => ['owner_name', 'O campo nome do responsável não pode ter mais de 255 caracteres.'],
]);

it('recusa o cadastro sem um dos campos obrigatórios', function (string $campo, string $mensagem): void {
    $payload = registerClinicPayload();
    unset($payload[$campo]);

    $this->postJson(REGISTER_CLINIC_URL, $payload)
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonPath("details.{$campo}", [$mensagem]);

    expect(ClinicRegistrationIntent::query()->count())->toBe(0);
    Notification::assertNothingSent();
})->with([
    'nome da clínica' => ['clinic_name', 'O campo nome da clínica é obrigatório.'],
    'nome do responsável' => ['owner_name', 'O campo nome do responsável é obrigatório.'],
    'e-mail' => ['email', 'O e-mail é obrigatório.'],
]);

it('não deixa o nome da clínica virar marcação no e-mail de confirmação', function (string $nome, string $marcacaoProibida): void {
    $html = registerClinicMailHtmlFor($nome);

    expect($html)->not->toMatch($marcacaoProibida)
        ->and($html)->toContain('Recebemos o cadastro da');
})->with([
    'link' => ['[regularize aqui](https://evil.example/pagar)', '/href="https:\/\/evil\.example/'],
    'ênfase' => ['Clínica **Bela** Pele', '/<(strong|em)\b[^>]*>Bela</'],
]);

it('mostra no e-mail de confirmação o nome da clínica como foi digitado', function (string $nome): void {
    expect(registerClinicMailHtmlFor($nome))->toContain('Recebemos o cadastro da '.e($nome).' com este endereço de e-mail.');
})->with([
    'nome com pontuação' => ['Estética Ana & Cia. - Unidade (Centro)'],
    'nome com caracteres de marcação' => ['Studio_Bela [Centro] *VIP*'],
]);

describe('endereço que já tem conta', function (): void {
    beforeEach(function (): void {
        User::factory()->create(['email' => 'ja.cliente@clinicabelapele.app.br']);
        User::factory()->create(['email' => 'removida@clinicabelapele.app.br'])->delete();
    });

    it('responde igual ao endereço inédito, não grava intenção e envia o aviso de conta existente no lugar do link', function (string $email, string $destino): void {
        $this->postJson(REGISTER_CLINIC_URL, registerClinicPayload(['email' => $email]))
            ->assertStatus(202)
            ->assertExactJson(['data' => ['message' => 'Enviamos um e-mail para você confirmar o cadastro.']]);

        expect(ClinicRegistrationIntent::query()->count())->toBe(0);
        Notification::assertSentOnDemandTimes(ClinicRegistrationAccountExistsNotification::class, 1);
        Notification::assertSentOnDemand(
            ClinicRegistrationAccountExistsNotification::class,
            fn (ClinicRegistrationAccountExistsNotification $notification, array $channels, AnonymousNotifiable $notifiable): bool => ($notifiable->routes['mail'] ?? null) === $destino,
        );
        Notification::assertSentOnDemandTimes(ClinicRegistrationConfirmationNotification::class, 0);
    })->with([
        'conta ativa' => ['ja.cliente@clinicabelapele.app.br', 'ja.cliente@clinicabelapele.app.br'],
        'conta ativa com outra caixa' => ['Ja.Cliente@ClinicaBelaPele.App.Br', 'ja.cliente@clinicabelapele.app.br'],
        'conta removida' => ['removida@clinicabelapele.app.br', 'removida@clinicabelapele.app.br'],
    ]);

    it('aponta o aviso para a tela de entrada, oferece a recuperação de senha e não repete nada do que veio no formulário', function (): void {
        $this->postJson(REGISTER_CLINIC_URL, registerClinicPayload([
            'email' => 'ja.cliente@clinicabelapele.app.br',
            'clinic_name' => 'Clínica Isca Phishing',
            'owner_name' => 'Fulano Impostor',
        ]))->assertStatus(202);

        Notification::assertSentOnDemand(
            ClinicRegistrationAccountExistsNotification::class,
            function (ClinicRegistrationAccountExistsNotification $notification): bool {
                $mail = $notification->toMail();
                $html = (string) $mail->render();

                expect((string) $mail->actionUrl)->toBe('https://app.luxclin.app.br/login')
                    ->and($html)->toContain('href="https://app.luxclin.app.br/forgot-password"')
                    ->and($html)->not->toContain('Isca Phishing')
                    ->and($html)->not->toContain('Impostor');

                return true;
            },
        );
    });

    it('não envia e-mail algum quando o endereço com conta foi devolvido pelo provedor', function (): void {
        UndeliverableAddress::factory()->create(['address' => 'ja.cliente@clinicabelapele.app.br']);

        $this->postJson(REGISTER_CLINIC_URL, registerClinicPayload(['email' => 'ja.cliente@clinicabelapele.app.br']))
            ->assertStatus(202);

        expect(ClinicRegistrationIntent::query()->count())->toBe(0);
        Notification::assertNothingSent();
    });

    it('recusa domínio sem servidor de e-mail com o mesmo erro para endereço com e sem conta', function (): void {
        app(MxResolverInterface::class)->withoutMx('semmx.app.br');
        User::factory()->create(['email' => 'cliente@semmx.app.br']);

        $comConta = $this->postJson(REGISTER_CLINIC_URL, registerClinicPayload(['email' => 'cliente@semmx.app.br']));
        $semConta = $this->postJson(REGISTER_CLINIC_URL, registerClinicPayload(['email' => 'outro@semmx.app.br']));

        $comConta->assertUnprocessable();
        expect($comConta->json())->toBe($semConta->json());
        Notification::assertNothingSent();
    });
});

describe('processamento na fila', function (): void {
    beforeEach(function (): void {
        Queue::fake();
        User::factory()->create(['email' => 'ja.cliente@clinicabelapele.app.br']);
    });

    it('na requisição só enfileira o processamento, sem gravar intenção nem enviar e-mail', function (string $email): void {
        $this->postJson(REGISTER_CLINIC_URL, registerClinicPayload(['email' => $email]))->assertStatus(202);

        Queue::assertPushed(ProcessClinicRegistration::class, fn (ProcessClinicRegistration $job): bool => $job->email === $email);
        Queue::assertCount(1);
        expect(ClinicRegistrationIntent::query()->count())->toBe(0);
        Notification::assertNothingSent();
    })->with([
        'endereço inédito' => ['maria.souza@clinicabelapele.app.br'],
        'endereço com conta' => ['ja.cliente@clinicabelapele.app.br'],
    ]);

    it('grava o aceite com a hora da requisição mesmo quando o processamento roda depois', function (): void {
        $this->postJson(REGISTER_CLINIC_URL, registerClinicPayload())->assertStatus(202);

        Carbon::setTestNow('2026-10-09 12:30:00');

        $job = Queue::pushed(ProcessClinicRegistration::class)->sole();
        $job->handle(app(ClinicRegistrationService::class));

        expect(ClinicRegistrationIntent::query()->sole()->terms_accepted_at->toDateTimeString())->toBe('2026-10-09 12:00:00');
    });
});

it('grava na fila o processamento do cadastro cifrado, sem o nome da clínica, o nome e o e-mail do owner nem o IP do aceite em claro', function (): void {
    config(['queue.default' => 'database']);

    $this->postJson(REGISTER_CLINIC_URL, registerClinicPayload(), ['REMOTE_ADDR' => '203.0.113.42'])->assertStatus(202);

    $payload = json_decode((string) DB::table('jobs')->sole()->payload, true);

    expect($payload['displayName'])->toBe(ProcessClinicRegistration::class)
        ->and($payload['data']['command'])
        ->not->toContain('maria.souza@clinicabelapele.app.br')
        ->not->toContain('Maria Souza')
        ->not->toContain('Clínica Bela Pele')
        ->not->toContain('203.0.113.42');
});

describe('reenvio do cadastro pendente', function (): void {
    it('substitui a intenção pendente do endereço, renovando prazo e aceite, e só o link mais recente abre a sessão', function (): void {
        PassportProxyClient::configure();
        config(['auth.registration_intent_expire_hours' => 48]);

        $this->postJson(REGISTER_CLINIC_URL, registerClinicPayload(['clinic_name' => 'Clínica Primeira']), ['REMOTE_ADDR' => '203.0.113.10'])
            ->assertStatus(202);

        $this->travelTo(Carbon::parse('2026-10-09 18:00:00'));

        $this->postJson(REGISTER_CLINIC_URL, registerClinicPayload([
            'clinic_name' => 'Clínica Segunda',
            'email' => 'Maria.Souza@ClinicaBelaPele.App.Br',
        ]), ['REMOTE_ADDR' => '203.0.113.11'])->assertStatus(202);

        [$linkAntigo, $linkNovo] = registerClinicLinksSentTo('maria.souza@clinicabelapele.app.br');
        $intent = ClinicRegistrationIntent::query()->sole();

        expect(registerClinicTokenOf($linkNovo))->not->toBe(registerClinicTokenOf($linkAntigo))
            ->and($intent->clinic_name)->toBe('Clínica Segunda')
            ->and($intent->terms_accepted_ip)->toBe('203.0.113.11')
            ->and($intent->terms_accepted_at->toDateTimeString())->toBe('2026-10-09 18:00:00')
            ->and($intent->expires_at->toDateTimeString())->toBe('2026-10-11 18:00:00');

        $this->postJson('/api/v1/onboarding/session', ['token' => registerClinicTokenOf($linkAntigo)])
            ->assertUnprocessable()
            ->assertJsonPath('details.token', ['Link inválido ou expirado. Solicite um novo convite.']);

        $this->postJson('/api/v1/onboarding/session', ['token' => registerClinicTokenOf($linkNovo)])->assertOk();

        expect(Clinic::query()->where('name', 'Clínica Segunda')->count())->toBe(1);
    });
});

describe('limite de taxa', function (): void {
    it('recusa com 429 padronizado e Retry-After o cadastro que passa do teto por minuto da mesma origem', function (): void {
        foreach (range(1, 5) as $tentativa) {
            $this->postJson(REGISTER_CLINIC_URL, registerClinicPayload(['email' => "pessoa{$tentativa}@clinicabelapele.app.br"]), ['REMOTE_ADDR' => '203.0.113.20'])
                ->assertStatus(202);
        }

        $barrada = $this->postJson(REGISTER_CLINIC_URL, registerClinicPayload(['email' => 'pessoa6@clinicabelapele.app.br']), ['REMOTE_ADDR' => '203.0.113.20'])
            ->assertStatus(429)
            ->assertJsonPath('code', 'TOO_MANY_REQUESTS');

        expect((int) $barrada->headers->get('Retry-After'))->toBeGreaterThan(0);
    });

    it('conta o teto por hora do endereço através de origens e grafias diferentes, igual para endereço com e sem conta', function (string $endereco): void {
        User::factory()->create(['email' => 'ja.cliente@clinicabelapele.app.br']);
        $grafias = [$endereco, strtoupper($endereco), '  '.ucfirst($endereco).'  ', $endereco];
        $respostas = [];

        foreach ($grafias as $i => $grafia) {
            $resposta = $this->postJson(REGISTER_CLINIC_URL, registerClinicPayload(['email' => $grafia]), ['REMOTE_ADDR' => '198.51.100.'.($i + 1)]);
            $respostas[] = [$resposta->status(), $resposta->json()];
        }

        expect($respostas)->toBe([
            [202, ['data' => ['message' => 'Enviamos um e-mail para você confirmar o cadastro.']]],
            [202, ['data' => ['message' => 'Enviamos um e-mail para você confirmar o cadastro.']]],
            [202, ['data' => ['message' => 'Enviamos um e-mail para você confirmar o cadastro.']]],
            [429, ['error' => true, 'code' => 'TOO_MANY_REQUESTS', 'message' => 'Muitas tentativas. Aguarde alguns instantes e tente de novo.']],
        ]);
    })->with([
        'endereço sem conta' => ['maria.souza@clinicabelapele.app.br'],
        'endereço com conta' => ['ja.cliente@clinicabelapele.app.br'],
    ]);
});
