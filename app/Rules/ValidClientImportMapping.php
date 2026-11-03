<?php

declare(strict_types=1);

namespace App\Rules;

use App\Enums\ClientImportField;
use App\Support\CsvSheet;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Contracts\Validation\ValidatorAwareRule;
use Illuminate\Validation\Validator;

class ValidClientImportMapping implements ValidationRule, ValidatorAwareRule
{
    public bool $implicit = true;

    private Validator $validator;

    /**
     * @param  Closure(): CsvSheet  $sheet
     */
    public function __construct(
        private readonly Closure $sheet,
        private readonly string $fileAttribute,
    ) {}

    public function setValidator(Validator $validator): static
    {
        $this->validator = $validator;

        return $this;
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if ($this->validator->errors()->has($this->fileAttribute)) {
            return;
        }

        if ($value !== null && ! is_array($value)) {
            $fail('A associação de colunas precisa ser um objeto {campo: coluna}.');

            return;
        }

        $header = ($this->sheet)()->header();

        if ($value !== null) {
            $this->validateGiven($value, count($header), $fail);
        }

        $mapping = $value ?? ClientImportField::associate($header);

        foreach (ClientImportField::cases() as $field) {
            if ($field->isRequired() && ! array_key_exists($field->value, $mapping)) {
                $fail("Associe uma coluna a {$field->label()}.");
            }
        }
    }

    /**
     * @param  array<mixed>  $given
     */
    private function validateGiven(array $given, int $columns, Closure $fail): void
    {
        $fieldsByColumn = [];

        foreach ($given as $key => $index) {
            $field = ClientImportField::tryFrom((string) $key);

            if ($field === null) {
                $fail("O campo {$key} não existe na importação.");

                continue;
            }

            $column = filter_var($index, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);

            if ($column === false || $column >= $columns) {
                $fail("A coluna de {$field->label()} não existe no arquivo.");

                continue;
            }

            if (array_key_exists($column, $fieldsByColumn)) {
                $fail("A mesma coluna está associada a {$fieldsByColumn[$column]->label()} e a {$field->label()}.");

                continue;
            }

            $fieldsByColumn[$column] = $field;
        }
    }
}
