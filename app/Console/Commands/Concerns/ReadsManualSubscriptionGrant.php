<?php

declare(strict_types=1);

namespace App\Console\Commands\Concerns;

use App\DTOs\Billing\ManualSubscriptionGrant;
use App\Enums\BillingInterval;
use App\Enums\PlanCode;
use Carbon\CarbonImmutable;
use Carbon\Exceptions\InvalidFormatException;

trait ReadsManualSubscriptionGrant
{
    protected const GRANT_OPTIONS = '
        {--plan= : Plano concedido: essencial, profissional ou premium}
        {--interval= : Ciclo de referência, monthly ou annual (opcional)}
        {--until= : Último dia do plano, AAAA-MM-DD, no fuso da clínica}
        {--indefinite : Plano sem data de fim}';

    private function hasGrantOptions(): bool
    {
        return filled($this->option('plan'))
            || filled($this->option('interval'))
            || filled($this->option('until'))
            || $this->option('indefinite') === true;
    }

    private function manualGrant(): ?ManualSubscriptionGrant
    {
        $error = $this->grantError();

        if ($error !== null) {
            return $this->refuseGrant($error);
        }

        $indefinite = $this->option('indefinite') === true;

        return new ManualSubscriptionGrant(
            PlanCode::from((string) $this->option('plan')),
            BillingInterval::tryFrom((string) $this->option('interval')),
            $indefinite ? null : $this->option('until'),
        );
    }

    private function grantError(): ?string
    {
        $until = $this->option('until');
        $indefinite = $this->option('indefinite') === true;

        return match (true) {
            PlanCode::tryFrom((string) $this->option('plan')) === null => 'Informe o plano com --plan: '.$this->choices(PlanCode::cases()).'.',
            filled($this->option('interval')) && BillingInterval::tryFrom((string) $this->option('interval')) === null => 'Ciclo inválido em --interval: use '.$this->choices(BillingInterval::cases()).'.',
            filled($until) === $indefinite => 'Informe o prazo com --until=AAAA-MM-DD ou com --indefinite, um dos dois.',
            ! $indefinite && ! $this->isCalendarDate($until) => "Data inválida em --until: {$until}. Use AAAA-MM-DD.",
            default => null,
        };
    }

    private function isCalendarDate(string $value): bool
    {
        try {
            $date = CarbonImmutable::createFromFormat('!Y-m-d', $value);
        } catch (InvalidFormatException) {
            return false;
        }

        return $date !== null && $date->format('Y-m-d') === $value;
    }

    private function grantLabel(ManualSubscriptionGrant $grant): string
    {
        $period = $grant->untilDate === null ? 'sem data de fim' : "até {$grant->untilDate}, inclusive";
        $interval = $grant->interval === null ? '' : ", {$grant->interval->value}";

        return "plano {$grant->plan->value}{$interval}, {$period}";
    }

    private function refuseGrant(string $message): null
    {
        $this->components->error($message);

        return null;
    }

    private function choices(array $cases): string
    {
        return implode(', ', array_column($cases, 'value'));
    }
}
