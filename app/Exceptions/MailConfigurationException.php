<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

class MailConfigurationException extends RuntimeException
{
    public static function deliveringMailerWithLocalFrontend(string $mailer, string $frontendUrl): self
    {
        $state = $frontendUrl === '' ? 'está vazia' : "aponta para {$frontendUrl}";

        return new self(
            "O mailer {$mailer} entrega e-mail de verdade, mas APP_FRONTEND_URL {$state}. ".
            'O link sairia apontando para a máquina de quem enviou, e a devolução queimaria a '.
            'reputação do domínio de envio. Defina APP_FRONTEND_URL com a URL pública do frontend, '.
            'ou mande o e-mail para o Mailpit local (MAIL_MAILER=smtp com MAIL_HOST=mailpit), '.
            'que não entrega nada para fora.'
        );
    }
}
