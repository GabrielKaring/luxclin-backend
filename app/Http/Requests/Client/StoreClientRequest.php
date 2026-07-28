<?php

declare(strict_types=1);

namespace App\Http\Requests\Client;

use App\Rules\UniqueEmail;
use Illuminate\Contracts\Validation\ValidationRule;

class StoreClientRequest extends ClientRequest
{
    protected function emailUniqueRule(): ValidationRule
    {
        return new UniqueEmail;
    }
}
