<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Client\ClientExportService;
use Illuminate\Console\Command;

class ExpireClientExportsCommand extends Command
{
    protected $signature = 'clients:expire-exports';

    protected $description = 'Apaga o arquivo das exportações de pacientes vencidas e as marca como expiradas';

    public function handle(ClientExportService $exports): int
    {
        $result = $exports->expireDue();

        $this->components->info(sprintf('%d exportação(ões) de pacientes expirada(s).', $result->expired));

        if ($result->failed > 0) {
            $this->components->error(sprintf('%d exportação(ões) não saíram do disco, ver log.', $result->failed));

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
