<?php

declare(strict_types=1);

namespace App\Http\Requests\Client;

use App\Http\Requests\Client\Concerns\InteractsWithClientImportOptions;
use App\Rules\ValidClientImportFile;
use App\Rules\ValidClientImportMapping;
use App\Support\CsvSheet;
use Illuminate\Foundation\Http\FormRequest;

class StoreClientImportRequest extends FormRequest
{
    use InteractsWithClientImportOptions;

    private const MAX_KILOBYTES = 2048;

    private ?CsvSheet $sheet = null;

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'file' => ['bail', 'required', 'file', 'extensions:csv', 'max:'.self::MAX_KILOBYTES, new ValidClientImportFile($this->sheet(...))],
            'mapping' => [new ValidClientImportMapping(fn (): array => $this->sheet()->header(), 'file')],
            ...$this->defaultGenderRules(),
        ];
    }

    public function messages(): array
    {
        return [
            'file.required' => 'Envie o arquivo CSV.',
            'file.file' => 'Envie o arquivo CSV.',
            'file.extensions' => 'O arquivo precisa ser .csv.',
            'file.max' => 'O arquivo pode ter no máximo 2 MB.',
            ...$this->defaultGenderMessages(),
        ];
    }

    public function sheet(): CsvSheet
    {
        return $this->sheet ??= new CsvSheet((string) $this->file('file')?->getRealPath());
    }

    public function bodyParameters(): array
    {
        return [
            'file' => ['description' => 'Planilha CSV de até 2 MB e 2.000 linhas, com cabeçalho, separada por ; ou ,, em UTF-8 ou Windows-1252.'],
            ...$this->importOptionsBodyParameters(''),
        ];
    }
}
