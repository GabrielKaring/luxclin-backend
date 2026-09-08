<?php

declare(strict_types=1);

use App\Enums\InvitationContext;
use App\Models\Clinic;
use App\Models\User;
use App\Notifications\PasswordResetNotification;
use App\Repositories\Contracts\InvitationTokenRepositoryInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

const FORGOT_URL = '/api/v1/auth/forgot-password';

function forgotUser(string $email, array $attributes = []): User
{
    return User::factory()->create(array_merge([
        'clinic_id' => Clinic::factory()->create()->id,
        'email' => $email,
    ], $attributes));
}

function forgotRows(User $user, InvitationContext $context): Collection
{
    return DB::table('invitation_tokens')
        ->where('user_id', $user->id)
        ->where('context', $context->value)
        ->get();
}

function forgotFrom(string $ip, string $email): TestResponse
{
    return test()->withServerVariables(['REMOTE_ADDR' => $ip])->postJson(FORGOT_URL, ['email' => $email]);
}

/**
 * Tokens em claro dos links enviados, na ordem de envio: o banco guarda só o
 * resumo, então o valor tem de ser lido de onde o dono da conta o leria.
 *
 * @return list<string>
 */
function forgotSentTokens(User $user): array
{
    $tokens = [];

    Notification::assertSentTo(
        $user,
        PasswordResetNotification::class,
        function (PasswordResetNotification $notification) use (&$tokens): bool {
            parse_str(
                (string) parse_url((string) $notification->toMail()->actionUrl, PHP_URL_QUERY),
                $query,
            );
            $tokens[] = (string) ($query['token'] ?? '');

            return true;
        },
    );

    return $tokens;
}

function forgotMailBody(User $user): string
{
    $lines = [];

    Notification::assertSentTo(
        $user,
        PasswordResetNotification::class,
        function (PasswordResetNotification $notification) use (&$lines): bool {
            $mail = $notification->toMail();
            $lines = array_merge($lines, $mail->introLines, $mail->outroLines, [
                $mail->viewData['highlightHeading'] ?? '',
                $mail->viewData['highlightBody'] ?? '',
            ]);

            return true;
        },
    );

    return implode("\n", array_map('strval', $lines));
}

beforeEach(function (): void {
    Carbon::setTestNow('2026-08-20 09:00:00');
    Notification::fake();

    $this->user = forgotUser('ana@clinica.com');
});

// ─── Solicitação de quem tem conta ativa ─────────────────────────────────────

it('emite o token de redefinição com 15 minutos de validade para a conta ativa', function (): void {
    $response = $this->postJson(FORGOT_URL, ['email' => 'ana@clinica.com'])
        ->assertOk()
        ->assertJsonStructure(['data' => ['message']]);

    expect($response->json('data.message'))->toBeString()->not->toBeEmpty();

    Notification::assertSentTo($this->user, PasswordResetNotification::class);

    $row = forgotRows($this->user, InvitationContext::PASSWORD_RESET)->sole();

    expect($row->expires_at)->toBe('2026-08-20 09:15:00')
        ->and($row->used_at)->toBeNull();
});

it('guarda apenas o resumo do token, deixando o valor em claro no e-mail', function (): void {
    $this->postJson(FORGOT_URL, ['email' => 'ana@clinica.com'])->assertOk();

    $token = forgotSentTokens($this->user)[0];
    $row = forgotRows($this->user, InvitationContext::PASSWORD_RESET)->sole();

    expect($token)->not->toBeEmpty()
        ->and($row->token_hash)->toBe(hash('sha256', $token))
        ->and($row->token_hash)->not->toBe($token)
        ->and(DB::table('invitation_tokens')->where('token_hash', $token)->count())->toBe(0);
});

it('manda o dono da conta para a tela de redefinição do frontend com o token na query', function (): void {
    Config::set('app.frontend_url', 'https://app.luxclin.test');

    $this->postJson(FORGOT_URL, ['email' => 'ana@clinica.com'])->assertOk();

    $token = forgotSentTokens($this->user)[0];
    $url = null;

    Notification::assertSentTo(
        $this->user,
        PasswordResetNotification::class,
        function (PasswordResetNotification $notification) use (&$url): bool {
            $url = (string) $notification->toMail()->actionUrl;

            return true;
        },
    );

    // O link é o acoplamento entre o e-mail e a tela: quem monta a URL é o urlFor(),
    // e é por ele que a tela do frontend descobre o formato esperado.
    expect($url)->toBe(PasswordResetNotification::urlFor($token));

    $parts = parse_url((string) $url);
    parse_str((string) ($parts['query'] ?? ''), $query);

    expect("{$parts['scheme']}://{$parts['host']}")->toBe('https://app.luxclin.test')
        ->and($parts['path'])->toBe('/reset-password')
        ->and($query['token'] ?? null)->toBe($token);
});

it('avisa no e-mail que o link expira em 15 minutos e vale uma única vez', function (): void {
    $this->postJson(FORGOT_URL, ['email' => 'ana@clinica.com'])->assertOk();

    $body = forgotMailBody($this->user);

    expect($body)->toContain('15 minutos')
        ->and($body)->toMatch('/(uma (única )?vez|uso único)/iu');
});

it('preserva o convite de onboarding do mesmo usuário ao emitir a redefinição', function (): void {
    app(InvitationTokenRepositoryInterface::class)->store(
        $this->user->id,
        InvitationContext::CLINIC_ONBOARDING,
        'convite-de-onboarding',
        now()->addHours(24),
    );

    $this->postJson(FORGOT_URL, ['email' => 'ana@clinica.com'])->assertOk();

    expect(forgotRows($this->user, InvitationContext::CLINIC_ONBOARDING)->pluck('token_hash')->all())
        ->toBe([hash('sha256', 'convite-de-onboarding')])
        ->and(forgotRows($this->user, InvitationContext::PASSWORD_RESET))->toHaveCount(1);
});

// ─── Intervalo mínimo entre duas solicitações da mesma conta ─────────────────

it('cala a segunda solicitação feita dentro dos dois minutos, sem mudar a resposta', function (): void {
    $primeira = $this->postJson(FORGOT_URL, ['email' => 'ana@clinica.com'])->assertOk();
    $tokenEmitido = forgotRows($this->user, InvitationContext::PASSWORD_RESET)->sole()->token_hash;

    $imediata = $this->postJson(FORGOT_URL, ['email' => 'ana@clinica.com']);

    expect($imediata->getStatusCode())->toBe($primeira->getStatusCode())
        ->and($imediata->getContent())->toBe($primeira->getContent());

    $this->travelTo(Carbon::parse('2026-08-20 09:01:59'));

    $quaseNoLimite = $this->postJson(FORGOT_URL, ['email' => 'ana@clinica.com']);

    expect($quaseNoLimite->getStatusCode())->toBe($primeira->getStatusCode())
        ->and($quaseNoLimite->getContent())->toBe($primeira->getContent());

    Notification::assertSentToTimes($this->user, PasswordResetNotification::class, 1);

    expect(forgotRows($this->user, InvitationContext::PASSWORD_RESET)->pluck('token_hash')->all())
        ->toBe([$tokenEmitido]);
});

it('volta a enviar o link depois de passados os dois minutos, descartando o token anterior', function (): void {
    $this->postJson(FORGOT_URL, ['email' => 'ana@clinica.com'])->assertOk();

    $this->travelTo(Carbon::parse('2026-08-20 09:02:01'));

    $this->postJson(FORGOT_URL, ['email' => 'ana@clinica.com'])->assertOk();

    Notification::assertSentToTimes($this->user, PasswordResetNotification::class, 2);

    $tokens = forgotSentTokens($this->user);

    expect($tokens)->toHaveCount(2)
        ->and($tokens[1])->not->toBe($tokens[0]);

    $rows = forgotRows($this->user, InvitationContext::PASSWORD_RESET);

    expect($rows->pluck('token_hash')->all())->toBe([hash('sha256', $tokens[1])])
        ->and($rows->sole()->expires_at)->toBe('2026-08-20 09:17:01');
});

// ─── Solicitações silenciosas: mesma resposta, nada enviado ─────────────────

dataset('solicitações sem efeito', [
    'e-mail sem conta' => [
        fn (): string => 'ninguem@clinica.com',
    ],
    'conta desativada' => [
        function (): string {
            forgotUser('inativo@clinica.com', ['is_active' => false]);

            return 'inativo@clinica.com';
        },
    ],
]);

it('responde à solicitação sem efeito exatamente como responde à bem-sucedida', function (Closure $arrange): void {
    $email = $arrange();

    $semEfeito = $this->postJson(FORGOT_URL, ['email' => $email]);
    $comEfeito = $this->postJson(FORGOT_URL, ['email' => 'ana@clinica.com']);

    expect($semEfeito->getStatusCode())->toBe($comEfeito->getStatusCode())
        ->and($semEfeito->getContent())->toBe($comEfeito->getContent());
})->with('solicitações sem efeito');

it('não envia nada nem grava token na solicitação sem efeito', function (Closure $arrange): void {
    $this->postJson(FORGOT_URL, ['email' => $arrange()])->assertOk();

    Notification::assertNothingSent();
    expect(DB::table('invitation_tokens')->count())->toBe(0);
})->with('solicitações sem efeito');

// ─── Payload recusado ────────────────────────────────────────────────────────

it('recusa a solicitação com e-mail malformado', function (mixed $email): void {
    $this->postJson(FORGOT_URL, ['email' => $email])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonStructure(['details' => ['email']]);

    Notification::assertNothingSent();
    expect(DB::table('invitation_tokens')->count())->toBe(0);
})->with([
    'ausente' => [null],
    'vazio' => [''],
    'sem arroba' => ['ana.clinica.com'],
    'lista' => [['ana@clinica.com', 'bruno@clinica.com']],
    'numérico' => [12345],
    'acima de 255 caracteres' => [fn (): string => str_repeat('a', 250).'@clinica.com'],
]);

// ─── Teto de solicitações ────────────────────────────────────────────────────

it('atende cinco solicitações do mesmo IP no minuto e barra a sexta', function (): void {
    foreach (range(1, 5) as $i) {
        forgotFrom('203.0.113.10', "alvo{$i}@clinica.com")->assertOk();
    }

    $barrada = forgotFrom('203.0.113.10', 'alvo6@clinica.com');

    $barrada->assertStatus(429)
        ->assertJsonPath('error', true)
        ->assertJsonPath('code', 'TOO_MANY_REQUESTS')
        ->assertJsonPath('message', 'Muitas tentativas. Aguarde alguns instantes e tente de novo.');

    expect($barrada->headers->get('Retry-After'))->not->toBeNull();
});

it('volta a atender o mesmo IP depois de virado o minuto', function (): void {
    foreach (range(1, 5) as $i) {
        forgotFrom('203.0.113.10', "alvo{$i}@clinica.com")->assertOk();
    }

    $this->travel(61)->seconds();

    forgotFrom('203.0.113.10', 'alvo6@clinica.com')->assertOk();
});

it('atende dez solicitações para o mesmo e-mail na hora e barra a décima primeira', function (): void {
    foreach (range(1, 10) as $i) {
        forgotFrom("203.0.113.{$i}", 'ana@clinica.com')->assertOk();
    }

    forgotFrom('198.51.100.7', 'ana@clinica.com')->assertStatus(429);
});

it('não deixa o teto de um e-mail alcançar a solicitação de outro', function (): void {
    foreach (range(1, 10) as $i) {
        forgotFrom("203.0.113.{$i}", 'ana@clinica.com')->assertOk();
    }

    forgotFrom('198.51.100.7', 'bruno@clinica.com')->assertOk();
});

it('volta a atender o mesmo e-mail depois de passada a hora', function (): void {
    foreach (range(1, 10) as $i) {
        forgotFrom("203.0.113.{$i}", 'ana@clinica.com')->assertOk();
    }

    $this->travel(61)->minutes();

    forgotFrom('198.51.100.7', 'ana@clinica.com')->assertOk();
});

it('não envia nada na solicitação barrada pelo teto', function (): void {
    forgotFrom('203.0.113.10', 'ana@clinica.com')->assertOk();

    foreach (range(2, 10) as $i) {
        forgotFrom("203.0.113.{$i}", 'ana@clinica.com')->assertOk();
    }

    forgotFrom('198.51.100.7', 'ana@clinica.com')->assertStatus(429);

    Notification::assertSentToTimes($this->user, PasswordResetNotification::class, 1);
});
