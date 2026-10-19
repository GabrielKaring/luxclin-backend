<?php

declare(strict_types=1);

namespace App\Http\Requests\Analytics;

use App\Http\Requests\Analytics\Concerns\InteractsWithAgeBand;
use Illuminate\Foundation\Http\FormRequest;

class ShowAgeBandPropensityRequest extends FormRequest
{
    use InteractsWithAgeBand;

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return $this->ageBandRules();
    }

    public function messages(): array
    {
        return $this->ageBandMessages();
    }

    public function queryParameters(): array
    {
        return $this->ageBandQueryParameter();
    }
}
