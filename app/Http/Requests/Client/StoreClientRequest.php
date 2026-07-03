<?php

declare(strict_types=1);

namespace App\Http\Requests\Client;

use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Unique;

class StoreClientRequest extends ClientRequest
{
    protected function emailUniqueRule(): Unique
    {
        return Rule::unique('users', 'email');
    }
}
