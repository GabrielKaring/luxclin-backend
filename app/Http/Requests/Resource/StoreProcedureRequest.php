<?php

declare(strict_types=1);

namespace App\Http\Requests\Resource;

use App\Http\Requests\Resource\Concerns\InteractsWithProcedureRules;
use Illuminate\Foundation\Http\FormRequest;

class StoreProcedureRequest extends FormRequest
{
    use InteractsWithProcedureRules;

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return $this->procedureRules();
    }
}
