<?php

declare(strict_types=1);

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

class BcryptSafeLength implements ValidationRule
{
    private const MAX_BYTES = 72;

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (is_string($value) && strlen($value) > self::MAX_BYTES) {
            $fail('A senha é longa demais. O limite é de '.self::MAX_BYTES.' bytes — letras com acento e emojis contam mais de um.');
        }
    }
}
