<?php

declare(strict_types=1);

namespace App\Services\Mail;

use App\Exceptions\MailConfigurationException;
use App\Support\Email;
use Illuminate\Support\Facades\Log;

class MailConfigurationGuard
{

    private const NON_DELIVERING_TRANSPORTS = ['log', 'array'];

    private const LOCAL_HOSTS = [
        '0.0.0.0',
        '::1',
        'host.docker.internal',
        'mailpit',
        'mailhog',
    ];

    public function ensureCanDispatch(): void
    {
        $mailer = (string) config('mail.default');

        if (! $this->delivers($mailer)) {
            return;
        }

        $frontendUrl = trim((string) config('app.frontend_url'));

        if (! $this->isLocalUrl($frontendUrl)) {
            return;
        }

        Log::error('Despacho de e-mail recusado: mailer de entrega real com frontend inalcançável.', [
            'mailer' => $mailer,
            'frontend_url' => $frontendUrl,
        ]);

        throw MailConfigurationException::deliveringMailerWithLocalFrontend($mailer, $frontendUrl);
    }

    private function delivers(string $mailer): bool
    {
        $transport = (string) config("mail.mailers.{$mailer}.transport");

        if (in_array($transport, self::NON_DELIVERING_TRANSPORTS, true)) {
            return false;
        }

        $host = $this->effectiveHost($mailer);

        return $host === '' || ! $this->isLocalHost($host);
    }

    private function effectiveHost(string $mailer): string
    {
        $url = trim((string) config("mail.mailers.{$mailer}.url"));

        if ($url !== '') {
            return (string) parse_url($url, PHP_URL_HOST);
        }

        return (string) config("mail.mailers.{$mailer}.host");
    }

    private function isLocalUrl(string $url): bool
    {
        if ($url === '') {
            return true;
        }

        $parts = parse_url($url);

        if ($parts === false) {
            return true;
        }

        $host = (string) ($parts['host'] ?? '');

        if ($host === '') {
            $host = explode(':', explode('/', $url)[0])[0];
        }

        return $host === '' || $this->isLocalHost($host);
    }

    private function isLocalHost(string $host): bool
    {
        $host = trim(rtrim(mb_strtolower(trim($host)), '.'), '[]');

        if ($host === '') {
            return false;
        }

        return in_array($host, self::LOCAL_HOSTS, true)
            || str_starts_with($host, '127.')
            || Email::isReservedDomain($host);
    }
}
