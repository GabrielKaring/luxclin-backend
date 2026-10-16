<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Console\Commands\Concerns\ReadsManualSubscriptionGrant;
use App\Exceptions\ClinicTrialException;
use App\Exceptions\ManualSubscriptionException;
use App\Services\Clinic\ClinicTrialService;
use App\Support\Cnpj;
use Illuminate\Console\Command;

class ConvertTrialCommand extends Command
{
    use ReadsManualSubscriptionGrant;

    protected $signature = 'clinic:convert-trial
        {document : CNPJ da clínica, com ou sem máscara}'.self::GRANT_OPTIONS;

    protected $description = 'Converte a clínica em teste gratuito para acesso ativo, com assinatura manual';

    public function handle(ClinicTrialService $trials): int
    {
        $grant = $this->manualGrant();

        if ($grant === null) {
            return self::FAILURE;
        }

        try {
            $clinic = $trials->convert($this->argument('document'), $grant);
        } catch (ClinicTrialException|ManualSubscriptionException $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        $this->components->info("Clínica {$clinic->name} (".Cnpj::format($clinic->document).') convertida para acesso ativo: '.$this->grantLabel($grant).'.');

        return self::SUCCESS;
    }
}
