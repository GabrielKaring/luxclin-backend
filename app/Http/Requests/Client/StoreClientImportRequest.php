<?php

declare(strict_types=1);

namespace App\Http\Requests\Client;

use App\Enums\Gender;
use App\Rules\ValidClientImportFile;
use App\Rules\ValidClientImportMapping;
use App\Support\CsvSheet;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreClientImportRequest extends FormRequest
{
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
            'default_gender' => ['nullable', Rule::enum(Gender::class)],
        ];
    }

    public function messages(): array
    {
        return [
            'file.required' => 'Envie o arquivo CSV.',
            'file.file' => 'Envie o arquivo CSV.',
            'file.extensions' => 'O arquivo precisa ser .csv.',
            'file.max' => 'O arquivo pode ter no máximo 2 MB.',
            'default_gender.enum' => 'Gênero padrão inválido. Use male, female ou other.',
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
            'mapping' => ['description' => 'Associação completa {campo: índice da coluna}, com o índice começando em 0. Campos: full_name, cpf, birth_date, phone, email, gender, guardian_name, guardian_cpf, notes. Sem ela, vale a associação automática pelo cabeçalho, e as linhas são recusadas por cada obrigatório que ficar sem coluna.', 'example' => ['full_name' => 0, 'cpf' => 1, 'birth_date' => 2, 'phone' => 3]],
            'default_gender' => ['description' => 'Gênero das linhas sem gênero: male, female ou other. Sem ele, essas linhas são recusadas.', 'example' => 'female'],
        ];
    }
}
