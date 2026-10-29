<?php

declare(strict_types=1);

namespace App\Exceptions;

use App\Enums\AppointmentConfirmationFailure;
use RuntimeException;

class AppointmentConfirmationException extends RuntimeException
{
    public function __construct(public readonly AppointmentConfirmationFailure $failure)
    {
        parent::__construct($failure->message());
    }
}
