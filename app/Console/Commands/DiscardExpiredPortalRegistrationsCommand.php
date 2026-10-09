<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Auth\PortalRegistrationService;
use Illuminate\Console\Command;

class DiscardExpiredPortalRegistrationsCommand extends Command
{
    protected $signature = 'portal:discard-expired-registrations';

    protected $description = 'Apaga as intenções de autocadastro do portal que venceram sem confirmação';

    public function handle(PortalRegistrationService $registrations): int
    {
        $discarded = $registrations->discardExpired();

        $this->components->info(sprintf('%d intenção(ões) de autocadastro do portal vencida(s) apagada(s).', $discarded));

        return self::SUCCESS;
    }
}
