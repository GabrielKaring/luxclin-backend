<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Enums\ClinicAccessStatus;
use Illuminate\Http\Request;

class EnsureClinicWritable extends ClinicAccessGate
{
    protected function guards(Request $request): bool
    {
        return ! $request->isMethodSafe();
    }

    protected function allows(ClinicAccessStatus $status): bool
    {
        return $status->allowsWrites();
    }
}
