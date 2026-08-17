<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\DTOs\Clinic\ProvisionedClinicData;
use App\Exceptions\ClinicProvisioningException;
use App\Repositories\Contracts\ClinicRepositoryInterface;
use App\Services\Clinic\ClinicProvisioningService;
use App\Support\Cnpj;
use Illuminate\Console\Command;

class ProvisionClinicCommand extends Command
{
    protected $signature = 'clinic:provision
        {name? : Nome da clínica}
        {document? : CNPJ da clínica, com ou sem máscara}
        {owner-name? : Nome do dono da clínica}
        {owner-email? : E-mail do dono da clínica}
        {--resend= : CNPJ da clínica cujo convite deve ser reenviado}';

    protected $description = 'Provisiona uma clínica cliente e convida o dono a concluir o cadastro';

    public function handle(ClinicProvisioningService $provisioning, ClinicRepositoryInterface $clinics): int
    {
        try {
            $result = $this->option('resend') !== null
                ? $this->resend($provisioning, $clinics)
                : $this->provision($provisioning);
        } catch (ClinicProvisioningException $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        return $result === null ? self::FAILURE : $this->report($result);
    }

    private function provision(ClinicProvisioningService $provisioning): ?ProvisionedClinicData
    {
        $missing = collect(['name', 'document', 'owner-name', 'owner-email'])
            ->reject(fn (string $argument): bool => filled($this->argument($argument)));

        if ($missing->isNotEmpty()) {
            $this->components->error('Faltam argumentos: '.$missing->implode(', ').'.');

            return null;
        }

        return $provisioning->provision(
            $this->argument('name'),
            $this->argument('document'),
            $this->argument('owner-name'),
            $this->argument('owner-email'),
        );
    }

    private function resend(ClinicProvisioningService $provisioning, ClinicRepositoryInterface $clinics): ?ProvisionedClinicData
    {
        $document = Cnpj::normalize($this->option('resend'));
        $clinic = $clinics->findByDocument($document);

        if ($clinic === null) {
            $this->components->error('Nenhuma clínica cadastrada com o CNPJ '.Cnpj::format($document).'.');

            return null;
        }

        return $provisioning->resendInvitation($clinic);
    }

    /**
     * A URL do convite é impressa de propósito: a notificação é enfileirada, então sem worker o
     * e-mail não sai — e este é o único caminho de recuperação sem mexer no banco.
     */
    private function report(ProvisionedClinicData $result): int
    {
        $this->newLine();
        $this->components->twoColumnDetail('<fg=green>Clínica</>', $result->clinic->name);
        $this->components->twoColumnDetail('Id', $result->clinic->id);
        $this->components->twoColumnDetail('CNPJ', Cnpj::format($result->clinic->document));
        $this->components->twoColumnDetail('Dono', "{$result->owner->name} <{$result->owner->email}>");
        $this->components->twoColumnDetail('Convite', $result->invitationUrl);
        $this->newLine();
        $this->components->info('E-mail de onboarding enfileirado. Sem worker de fila ativo ele não sai — use a URL acima.');

        return self::SUCCESS;
    }
}
