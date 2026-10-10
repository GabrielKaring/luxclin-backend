<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Enums\ClinicAccessStatus;
use Illuminate\Http\Request;

class EnsureClinicReadable extends ClinicAccessGate
{
    protected function guards(Request $request): bool
    {
        return true;
    }

    protected function allows(ClinicAccessStatus $status): bool
    {
        return $status->allowsReads();
    }
}
