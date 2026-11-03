<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Client\ClientImportExpiration;
use Illuminate\Console\Command;

class ExpireClientImportsCommand extends Command
{
    protected $signature = 'clients:expire-imports';

    protected $description = 'Expira as importações de pacientes vencidas ou paradas, apagando as linhas analisadas e os arquivos';

    public function handle(ClientImportExpiration $expiration): int
    {
        $result = $expiration->expireDue();

        $this->components->info(sprintf('%d importação(ões) de pacientes expirada(s).', $result->expired));

        if ($result->filesPending > 0) {
            $this->components->error(sprintf('%d arquivo(s) de importação não saíram do disco e ficaram pendentes, ver log.', $result->filesPending));

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
