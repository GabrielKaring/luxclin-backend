<?php

declare(strict_types=1);

namespace App\Exceptions;

use App\Enums\OnboardingStep;
use App\Enums\ResourceConflictKind;

/**
 * Conflito de estado no cadastro da clínica: 409, não 422 — o dado submetido
 * pode estar perfeito, o que não serve é o momento.
 */
class ClinicOnboardingException extends ResourceConflictException
{
    public static function stepOutOfOrder(OnboardingStep $current): self
    {
        $message = $current->isCompleted()
            ? 'O cadastro desta clínica já foi concluído.'
            : 'Este passo do cadastro não é o atual. Recarregue para continuar de onde parou.';

        return new self($message, ResourceConflictKind::OnboardingStep);
    }
}
