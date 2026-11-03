<?php

declare(strict_types=1);

namespace App\Rules;

use App\Support\CsvSheet;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

class ValidClientImportFile implements ValidationRule
{
    public const MAX_ROWS = 2000;

    /**
     * @param  Closure(): CsvSheet  $sheet
     */
    public function __construct(private readonly Closure $sheet) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $sheet = ($this->sheet)();

        if ($sheet->header() === []) {
            $fail('O arquivo não tem cabeçalho.');

            return;
        }

        $rows = $sheet->rowCount();

        if ($rows === 0) {
            $fail('O arquivo não tem nenhuma linha de paciente.');
        } elseif ($rows > self::MAX_ROWS) {
            $fail('Divida em arquivos de até 2.000 linhas.');
        }
    }
}
