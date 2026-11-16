<?php

declare(strict_types=1);

namespace App\Http\Requests\Client;

use App\Enums\PortalLinkRequestStatus;
use App\Http\Requests\Concerns\InteractsWithPageSize;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class IndexPortalLinkRequestsRequest extends FormRequest
{
    use InteractsWithPageSize;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'status' => ['nullable', Rule::enum(PortalLinkRequestStatus::class)],
            ...$this->pageSizeRules(),
        ];
    }

    public function status(): PortalLinkRequestStatus
    {
        return $this->enum('status', PortalLinkRequestStatus::class) ?? PortalLinkRequestStatus::Pending;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function queryParameters(): array
    {
        return [
            'status' => [
                'description' => 'Situação dos pedidos: pending, approved ou rejected. Ausente, pending.',
                'example' => PortalLinkRequestStatus::Pending->value,
            ],
            ...$this->pageSizeQueryParameters(),
        ];
    }
}
