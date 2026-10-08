<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Exceptions\ClinicTrialException;
use App\Services\Clinic\ClinicTrialService;
use App\Support\Cnpj;
use Illuminate\Console\Command;

class ConvertTrialCommand extends Command
{
    protected $signature = 'clinic:convert-trial
        {document : CNPJ da clínica, com ou sem máscara}';

    protected $description = 'Converte a clínica em teste gratuito para acesso ativo';

    public function handle(ClinicTrialService $trials): int
    {
        try {
            $clinic = $trials->convert($this->argument('document'));
        } catch (ClinicTrialException $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        $this->components->info("Clínica {$clinic->name} (".Cnpj::format($clinic->document).') convertida para acesso ativo.');

        return self::SUCCESS;
    }
}
