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
        $plan = PlanCode::tryFrom((string) $this->option('plan'));

        if ($plan === null) {
            return $this->refuseGrant('Informe o plano com --plan: '.$this->choices(PlanCode::cases()).'.');
        }

        $interval = BillingInterval::tryFrom((string) $this->option('interval'));

        if (filled($this->option('interval')) && $interval === null) {
            return $this->refuseGrant('Ciclo inválido em --interval: use '.$this->choices(BillingInterval::cases()).'.');
        }

        $until = $this->option('until');
        $indefinite = $this->option('indefinite') === true;

        if (filled($until) === $indefinite) {
            return $this->refuseGrant('Informe o prazo com --until=AAAA-MM-DD ou com --indefinite, um dos dois.');
        }

        if ($indefinite) {
            return new ManualSubscriptionGrant($plan, $interval, null);
        }

        if (! $this->isCalendarDate($until)) {
            return $this->refuseGrant("Data inválida em --until: {$until}. Use AAAA-MM-DD.");
        }

        return new ManualSubscriptionGrant($plan, $interval, $until);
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
