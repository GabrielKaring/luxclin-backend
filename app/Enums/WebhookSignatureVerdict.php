<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Resultado da verificação de assinatura do webhook.
 *
 * A recusa por configuração e a recusa por assinatura têm a mesma resposta HTTP
 * e significados opostos: uma é erro de operação, a outra é sinal de segurança.
 * Sem distinguir as duas, segredo faltando no ambiente parece ataque.
 */
enum WebhookSignatureVerdict
{
    case Valid;

    case SecretMissing;

    case SecretMalformed;

    case Invalid;
}
