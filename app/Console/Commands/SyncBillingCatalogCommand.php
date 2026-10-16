<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\DTOs\Billing\CatalogSyncEntry;
use App\Services\Billing\BillingCatalogService;
use Illuminate\Console\Command;

class SyncBillingCatalogCommand extends Command
{
    protected $signature = 'billing:catalog-sync';

    protected $description = 'Cria no gateway de pagamento os produtos dos preços ativos que ainda não têm produto e vincula os que já existem lá com o mesmo externalId';

    public function handle(BillingCatalogService $catalog): int
    {
        $entries = $catalog->syncWithGateway();

        if ($entries === []) {
            $this->components->info('Todos os preços ativos já têm produto no gateway.');

            return self::SUCCESS;
        }

        foreach ($entries as $entry) {
            $this->components->twoColumnDetail($entry->externalId, $entry->outcome->label());
        }

        $failed = array_filter($entries, fn (CatalogSyncEntry $entry): bool => ! $entry->outcome->succeeded());

        if ($failed !== []) {
            $this->components->error(sprintf('%d preço(s) sem produto no gateway.', count($failed)));

            return self::FAILURE;
        }

        $this->components->info(sprintf('%d preço(s) com produto no gateway.', count($entries)));

        return self::SUCCESS;
    }
}
