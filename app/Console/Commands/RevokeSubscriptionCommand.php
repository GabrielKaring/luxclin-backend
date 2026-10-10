<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Exceptions\ManualSubscriptionException;
use App\Services\Billing\ManualSubscriptionService;
use Illuminate\Console\Command;

class RevokeSubscriptionCommand extends Command
{
    protected $signature = 'billing:revoke
        {document : CNPJ da clínica, com ou sem máscara}';

    protected $description = 'Encerra a assinatura manual vigente da clínica, que passa ao plano Essencial';

    public function handle(ManualSubscriptionService $subscriptions): int
    {
        try {
            $subscription = $subscriptions->revoke($this->argument('document'));
        } catch (ManualSubscriptionException $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        $this->components->info("Assinatura {$subscription->plan->value} ({$subscription->source->value}) encerrada. A clínica passa ao plano essencial.");

        return self::SUCCESS;
    }
}
