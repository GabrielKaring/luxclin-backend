<?php

declare(strict_types=1);

namespace App\Exceptions;

use Illuminate\Validation\ValidationException;
use RuntimeException;

final class ProfessionalUnavailableException extends RuntimeException
{
    public function __construct(public readonly ValidationException $refusal)
    {
        parent::__construct($refusal->getMessage(), previous: $refusal);
    }
}
