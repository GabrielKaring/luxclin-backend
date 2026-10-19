<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Console\Commands\Concerns\ReadsManualSubscriptionGrant;
use App\Exceptions\ManualSubscriptionException;
use App\Services\Billing\ManualSubscriptionService;
use Illuminate\Console\Command;

class GrantSubscriptionCommand extends Command
{
    use ReadsManualSubscriptionGrant;

    protected $signature = 'billing:grant
        {document : CNPJ da clínica, com ou sem máscara}'.self::GRANT_OPTIONS;

    protected $description = 'Concede à clínica uma assinatura manual (cortesia), substituindo a manual vigente';

    public function handle(ManualSubscriptionService $subscriptions): int
    {
        $grant = $this->manualGrant();

        if ($grant === null) {
            return self::FAILURE;
        }

        try {
            $clinic = $subscriptions->grant($this->argument('document'), $grant);
        } catch (ManualSubscriptionException $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        $this->components->info("Assinatura manual concedida à clínica {$clinic->name}: ".$this->grantLabel($grant).'.');

        return self::SUCCESS;
    }
}
