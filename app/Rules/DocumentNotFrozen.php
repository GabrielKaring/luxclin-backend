<?php

declare(strict_types=1);

namespace App\Rules;

use App\Enums\ClinicDocumentRefusal;
use App\Services\Billing\BillingSubscriptionService;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

class DocumentNotFrozen implements ValidationRule
{
    public function __construct(private readonly ?string $clinicId) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if ($this->clinicId === null || ! is_string($value)) {
            return;
        }

        if (app(BillingSubscriptionService::class)->blocksDocumentChange($this->clinicId, $value)) {
            $fail(ClinicDocumentRefusal::FROZEN->message());
        }
    }
}
