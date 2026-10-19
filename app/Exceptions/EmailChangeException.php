<?php

declare(strict_types=1);

namespace App\Exceptions;

use App\Enums\EmailChangeFailure;
use RuntimeException;

class EmailChangeException extends RuntimeException
{
    public function __construct(public readonly EmailChangeFailure $failure)
    {
        parent::__construct($failure->message());
    }
}
