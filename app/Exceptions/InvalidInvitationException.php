<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/**
 * O convite apresentado não vale mais. Sem mensagem para o usuário de propósito:
 * quem traduz é o serviço de onboarding, dono do texto, num ponto só.
 */
class InvalidInvitationException extends RuntimeException {}
