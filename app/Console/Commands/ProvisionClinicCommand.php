<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Console\Commands\Concerns\ReadsManualSubscriptionGrant;
use App\DTOs\Clinic\ProvisionedClinicData;
use App\Enums\ClinicAccessStatus;
use App\Exceptions\ClinicProvisioningException;
use App\Exceptions\ManualSubscriptionException;
use App\Services\Billing\EffectivePlan;
use App\Services\Billing\EntitlementService;
use App\Services\Clinic\ClinicAccess;
use App\Services\Clinic\ClinicAccessService;
use App\Services\Clinic\ClinicProvisioningService;
use App\Support\Cnpj;
use Illuminate\Console\Command;

class ProvisionClinicCommand extends Command
{
    use ReadsManualSubscriptionGrant;

    protected $signature = 'clinic:provision
        {name? : Nome da clínica}
        {document? : CNPJ da clínica, com ou sem máscara}
        {owner-name? : Nome do dono da clínica}
        {owner-email? : E-mail do dono da clínica}
        {--resend= : CNPJ da clínica cujo convite deve ser reenviado}
        {--trial : Provisiona a clínica em teste gratuito}'.self::GRANT_OPTIONS;

    protected $description = 'Provisiona uma clínica cliente, em teste gratuito ou com assinatura manual, e convida o dono a concluir o cadastro';

    public function handle(ClinicProvisioningService $provisioning, ClinicAccessService $access, EntitlementService $entitlements): int
    {
        $conflict = $this->optionConflict();

        if ($conflict !== null) {
            $this->components->error($conflict);

            return self::FAILURE;
        }

        try {
            $result = $this->option('resend') !== null
                ? $provisioning->resendInvitation($this->option('resend'))
                : $this->provision($provisioning);
        } catch (ClinicProvisioningException|ManualSubscriptionException $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        return $result === null
            ? self::FAILURE
            : $this->report($result, $access->accessOf($result->clinic), $entitlements->planOf($result->clinic));
    }

    private function optionConflict(): ?string
    {
        $resend = $this->option('resend') !== null;

        return match (true) {
            $resend && $this->option('trial') => 'A opção --trial não vale com --resend: o reenvio do convite não muda o acesso da clínica.',
            ($resend || $this->option('trial')) && $this->hasGrantOptions() => 'As opções --plan, --interval, --until e --indefinite valem só na criação sem --trial: o teste já dá o plano dele e o reenvio não muda o plano.',
            default => null,
        };
    }

    private function provision(ClinicProvisioningService $provisioning): ?ProvisionedClinicData
    {
        $missing = collect(['name', 'document', 'owner-name', 'owner-email'])
            ->reject(fn (string $argument): bool => filled($this->argument($argument)));

        if ($missing->isNotEmpty()) {
            $this->components->error('Faltam argumentos: '.$missing->implode(', ').'.');

            return null;
        }

        $trial = (bool) $this->option('trial');
        $grant = $trial ? null : $this->manualGrant();

        if (! $trial && $grant === null) {
            return null;
        }

        return $provisioning->provision(
            $this->argument('name'),
            $this->argument('document'),
            $this->argument('owner-name'),
            $this->argument('owner-email'),
            $trial,
            $grant,
        );
    }

    /**
     * A URL do convite é impressa de propósito: a notificação é enfileirada, então sem worker o
     * e-mail não sai — e este é o único caminho de recuperação sem mexer no banco.
     */
    private function report(ProvisionedClinicData $result, ClinicAccess $access, EffectivePlan $plan): int
    {
        $this->newLine();
        $this->components->twoColumnDetail('<fg=green>Clínica</>', $result->clinic->name);
        $this->components->twoColumnDetail('Id', $result->clinic->id);
        $this->components->twoColumnDetail('CNPJ', Cnpj::format($result->clinic->document));
        $this->components->twoColumnDetail('Acesso', $this->accessLabel($access));
        $this->components->twoColumnDetail('Plano', $plan->source === null ? "{$plan->code->value} (sem assinatura)" : "{$plan->code->value} ({$plan->source->value})");
        $this->components->twoColumnDetail('Dono', "{$result->owner->name} <{$result->owner->email}>");
        $this->components->twoColumnDetail('Convite', $result->invitationUrl);
        $this->newLine();

        if ($this->option('trial') && $access->status !== ClinicAccessStatus::Trial) {
            $this->components->warn('O e-mail do dono ou o CNPJ já passou por outra clínica: a clínica foi criada sem o teste gratuito.');
        }

        $this->components->info('E-mail de onboarding enfileirado. Sem worker de fila ativo ele não sai — use a URL acima.');

        return self::SUCCESS;
    }

    // A data é a do fim do estado atual; o bloqueio não tem fim marcado.
    private function accessLabel(ClinicAccess $access): string
    {
        $until = match ($access->status) {
            ClinicAccessStatus::Trial => $access->trialEndsAt,
            ClinicAccessStatus::TrialExpired => $access->deletionAt,
            ClinicAccessStatus::Active => $access->currentPeriodEnd,
            ClinicAccessStatus::PastDue => $access->graceEndsAt,
            ClinicAccessStatus::Suspended, ClinicAccessStatus::Canceled => $access->blockedAt,
            ClinicAccessStatus::Blocked => null,
        };

        return $until === null
            ? $access->status->value
            : "{$access->status->value} até {$until->toISOString()}";
    }
}
