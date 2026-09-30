<?php

declare(strict_types=1);

namespace App\Rules;

use App\Models\Procedure;
use App\Repositories\Contracts\ProcedureRepositoryInterface;
use Closure;
use Illuminate\Contracts\Validation\DataAwareRule;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

class IsActiveClinicProcedure implements DataAwareRule, ValidationRule
{
    /** @var array<string, mixed> */
    protected array $data = [];

    /** @var array<string, true>|null */
    private ?array $activeIds = null;

    /**
     * @param  array<string, mixed>  $data
     */
    public function setData(array $data): static
    {
        $this->data = $data;

        return $this;
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || ! Str::isUuid($value)) {
            $fail('Procedimento não encontrado ou inativo.');

            return;
        }

        $clinicId = Auth::guard('api')->user()?->clinic_id;

        if ($clinicId === null) {
            $fail('Sessão inválida.');

            return;
        }

        if (! isset($this->activeIds($clinicId, $attribute, $value)[Str::lower($value)])) {
            $fail('Procedimento não encontrado ou inativo.');
        }
    }

    /**
     * @return array<string, true>
     */
    private function activeIds(string $clinicId, string $attribute, string $value): array
    {
        return $this->activeIds ??= app(ProcedureRepositoryInterface::class)
            ->findManyForClinic($clinicId, $this->candidates($attribute, $value))
            ->filter(fn (Procedure $procedure): bool => $procedure->is_active)
            ->mapWithKeys(fn (Procedure $procedure): array => [Str::lower($procedure->id) => true])
            ->all();
    }

    /**
     * @return list<string>
     */
    private function candidates(string $attribute, string $value): array
    {
        $siblings = Str::contains($attribute, '.')
            ? Arr::get($this->data, Str::beforeLast($attribute, '.'))
            : null;

        return is_array($siblings)
            ? array_values(array_filter($siblings, is_string(...)))
            : [$value];
    }
}
