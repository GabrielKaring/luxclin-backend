<?php

declare(strict_types=1);

namespace Tests\Support;

use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\RawMessage;

/**
 * Transporte que recusa toda entrega, imitando o provedor externo derrubando o
 * envio (chave inválida, domínio não verificado, destinatário recusado).
 */
final class FailingMailTransport implements TransportInterface
{
    public function __construct(private readonly string $reason) {}

    public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
    {
        throw new TransportException($this->reason);
    }

    public function __toString(): string
    {
        return 'failing://provedor';
    }
}
