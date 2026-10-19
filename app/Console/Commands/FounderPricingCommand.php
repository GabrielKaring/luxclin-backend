<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Exceptions\ManualSubscriptionException;
use App\Services\Billing\ManualSubscriptionService;
use Illuminate\Console\Command;

class FounderPricingCommand extends Command
{
    protected $signature = 'billing:founder
        {document : CNPJ da clínica, com ou sem máscara}
        {--enable : Dá à clínica o preço de fundadora}
        {--disable : Tira da clínica o preço de fundadora}';

    protected $description = 'Liga ou desliga o preço de fundadora da clínica';

    public function handle(ManualSubscriptionService $subscriptions): int
    {
        $enable = $this->option('enable') === true;

        if ($enable === ($this->option('disable') === true)) {
            $this->components->error('Use --enable ou --disable, um dos dois.');

            return self::FAILURE;
        }

        try {
            $clinic = $subscriptions->setFounderPricing($this->argument('document'), $enable);
        } catch (ManualSubscriptionException $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        $this->components->info($enable
            ? "Clínica {$clinic->name} com preço de fundadora."
            : "Clínica {$clinic->name} sem preço de fundadora.");

        return self::SUCCESS;
    }
}
