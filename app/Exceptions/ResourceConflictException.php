<?php

declare(strict_types=1);

namespace App\Exceptions;

use Exception;

class ResourceConflictException extends Exception
{
    public function __construct(string $message = 'Conflito de recurso detectado.')
    {
        parent::__construct($message);
    }
}
