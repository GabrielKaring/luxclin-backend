<?php

declare(strict_types=1);

namespace App\Http\Requests\Settings;

use App\Enums\PermissionName;
use App\Rules\MatrixPermission;
use Illuminate\Foundation\Http\FormRequest;

class UpdatePermissionMatrixRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'permissions' => ['present', 'list'],
            'permissions.*' => ['required', 'distinct:strict', new MatrixPermission],
        ];
    }

    public function bodyParameters(): array
    {
        return [
            'permissions.*' => ['description' => 'Chave de permissão da matriz. A lista é o conjunto completo do papel, sem repetição.', 'example' => 'appointments.view-all'],
        ];
    }

    /**
     * @return list<PermissionName>
     */
    public function permissions(): array
    {
        return array_map(PermissionName::from(...), $this->validated('permissions'));
    }
}
