<?php

declare(strict_types=1);

namespace App\Rules;

use App\Enums\Gender;
use Illuminate\Validation\Rule;

final class ClientFieldRules
{
    /**
     * @return array<string, list<mixed>>
     */
    public static function rules(): array
    {
        return [
            'full_name' => ['required', 'string', 'max:255'],
            'cpf' => ['required', 'string', 'max:14', new ValidCpf],
            'birth_date' => ['required', 'date', 'before:today'],
            'phone' => ['required', 'string', 'max:20'],
            'email' => ['nullable', 'email', 'max:255'],
            'gender' => ['required', Rule::enum(Gender::class)],
            'notes' => ['nullable', 'string', 'max:1000'],
            'guardian_name' => ['nullable', 'string', 'max:255'],
            'guardian_cpf' => ['nullable', 'string', 'max:14', new ValidCpf],
        ];
    }
}
