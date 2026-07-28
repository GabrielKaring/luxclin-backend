<?php

declare(strict_types=1);

namespace App\Http\Requests\Client;

use App\Rules\UniqueEmail;
use Illuminate\Contracts\Validation\ValidationRule;

class UpdateClientRequest extends ClientRequest
{
    protected function emailUniqueRule(): ValidationRule
    {
        return new UniqueEmail($this->route('client')?->id);
    }
}
