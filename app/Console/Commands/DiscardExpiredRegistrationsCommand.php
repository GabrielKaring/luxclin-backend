<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Clinic\ClinicRegistrationService;
use Illuminate\Console\Command;

class DiscardExpiredRegistrationsCommand extends Command
{
    protected $signature = 'clinic:discard-expired-registrations';

    protected $description = 'Apaga as intenções de cadastro público que venceram sem confirmação';

    public function handle(ClinicRegistrationService $registrations): int
    {
        $discarded = $registrations->discardExpired();

        $this->components->info(sprintf('%d intenção(ões) de cadastro vencida(s) apagada(s).', $discarded));

        return self::SUCCESS;
    }
}
