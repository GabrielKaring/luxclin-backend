<?php

declare(strict_types=1);

namespace App\Exceptions;

use Exception;

class ResourceConflictException extends Exception
{
    /**
     * Identifica qual recurso gerou o conflito (ex.: 'professional', 'room',
     * 'equipment'). Exposto no corpo do 409 para o frontend tratar o feedback.
     */
    public function __construct(
        string $message = 'Conflito de recurso detectado.',
        public readonly ?string $conflict = null,
    ) {
        parent::__construct($message);
    }
}
