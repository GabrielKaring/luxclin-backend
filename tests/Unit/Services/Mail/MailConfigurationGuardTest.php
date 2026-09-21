<?php

declare(strict_types=1);

use App\Exceptions\MailConfigurationException;
use App\Services\Mail\MailConfigurationGuard;

function mailGuard(): MailConfigurationGuard
{
    return app(MailConfigurationGuard::class);
}

/**
 * @param  array<string, mixed>  $mailerConfig
 */
function useMailer(string $name, array $mailerConfig): void
{
    config([
        'mail.default' => $name,
        "mail.mailers.{$name}" => $mailerConfig,
    ]);
}

function ensuresWithoutThrowing(): void
{
    expect(fn () => mailGuard()->ensureCanDispatch())->not->toThrow(MailConfigurationException::class);
}

function ensuresThrowing(): void
{
    expect(fn () => mailGuard()->ensureCanDispatch())->toThrow(MailConfigurationException::class);
}

describe('transportes que não entregam de verdade', function (): void {
    it('libera o mailer log mesmo com o frontend local', function (): void {
        useMailer('log', ['transport' => 'log']);
        config(['app.frontend_url' => 'http://localhost:3000']);

        ensuresWithoutThrowing();
    });

    it('libera o mailer array mesmo com o frontend local', function (): void {
        useMailer('array', ['transport' => 'array']);
        config(['app.frontend_url' => 'http://localhost:3000']);

        ensuresWithoutThrowing();
    });

    it('libera o smtp local do Sail configurado por MAIL_HOST=mailpit', function (): void {
        useMailer('smtp', ['transport' => 'smtp', 'host' => 'mailpit']);
        config(['app.frontend_url' => 'http://localhost:3000']);

        ensuresWithoutThrowing();
    });
});

describe('transportes que entregam de verdade', function (): void {
    it('recusa quando o frontend aponta para localhost', function (): void {
        useMailer('resend', ['transport' => 'resend']);
        config(['app.frontend_url' => 'http://localhost:3000']);

        ensuresThrowing();
    });

    it('recusa por padrão um transporte desconhecido, mesmo sem host configurado', function (): void {
        useMailer('mystery-provider', ['transport' => 'mystery-provider']);
        config(['app.frontend_url' => 'http://localhost:3000']);

        ensuresThrowing();
    });

    it('recusa quando a chave url do mailer sobrepõe um host local herdado do exemplo', function (): void {
        useMailer('smtp', [
            'transport' => 'smtp',
            'host' => 'mailpit',
            'url' => 'smtp://user:pass@smtp.sendgrid.net:587',
        ]);
        config(['app.frontend_url' => 'http://localhost:3000']);

        ensuresThrowing();
    });

    it('libera quando o frontend é uma URL pública de verdade', function (): void {
        useMailer('resend', ['transport' => 'resend']);
        config(['app.frontend_url' => 'https://app.luxclin.com.br']);

        ensuresWithoutThrowing();
    });

    it('recusa frontend inalcançável', function (string $frontendUrl): void {
        useMailer('resend', ['transport' => 'resend']);
        config(['app.frontend_url' => $frontendUrl]);

        ensuresThrowing();
    })->with([
        'ausente' => [''],
        'relativa' => ['/app'],
        'ilegível para o parse_url' => ['http://:3000'],
        'loopback IPv4' => ['http://127.0.0.1'],
        'subdomínio de localhost' => ['http://sub.localhost'],
        'loopback IPv6' => ['http://[::1]'],
        'TLD reservado por RFC' => ['https://app.luxclin.test'],
    ]);
});

it('nomeia o mailer e a URL do frontend na mensagem da recusa', function (): void {
    useMailer('resend', ['transport' => 'resend']);
    config(['app.frontend_url' => 'http://localhost:3000']);

    try {
        mailGuard()->ensureCanDispatch();
        $this->fail('era esperado que a guarda recusasse o despacho.');
    } catch (MailConfigurationException $exception) {
        expect($exception->getMessage())
            ->toContain('resend')
            ->toContain('http://localhost:3000');
    }
});
