<?php

declare(strict_types=1);

namespace App\Rules;

use Illuminate\Validation\Validator;

class RejectsSingleWindow
{
    private const FIELDS = ['opening_time', 'closing_time'];

    private const MESSAGE = 'A janela única não é mais aceita: envie o horário de funcionamento por dia em business_hours.';

    public function __invoke(Validator $validator): void
    {
        $data = $validator->getData();

        foreach (self::FIELDS as $field) {
            if (array_key_exists($field, $data)) {
                $validator->errors()->add($field, self::MESSAGE);
            }
        }
    }
}
