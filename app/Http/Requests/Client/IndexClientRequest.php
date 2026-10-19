<?php

declare(strict_types=1);

namespace App\Http\Requests\Client;

use App\Http\Requests\Concerns\InteractsWithListingQuery;
use Illuminate\Foundation\Http\FormRequest;

class IndexClientRequest extends FormRequest
{
    use InteractsWithListingQuery;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return $this->listingRules();
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function queryParameters(): array
    {
        return $this->listingQueryParameters('Busca por nome, CPF ou telefone.', 'Maria');
    }
}
