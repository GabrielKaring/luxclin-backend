<?php

declare(strict_types=1);

namespace App\Http\Requests\Client;

use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Unique;

class UpdateClientRequest extends ClientRequest
{
    protected function emailUniqueRule(): Unique
    {
        return Rule::unique('users', 'email')->ignore($this->route('client')?->id);
    }
}
