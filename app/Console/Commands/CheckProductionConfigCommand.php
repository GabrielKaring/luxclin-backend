<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Deploy\ProductionConfigService;
use Illuminate\Console\Command;

class CheckProductionConfigCommand extends Command
{
    protected $signature = 'deploy:check-config';

    protected $description = 'Falha quando a configuração de produção é insegura, nomeando cada chave sem o valor';

    public function handle(ProductionConfigService $productionConfig): int
    {
        $violations = $productionConfig->violations();

        if ($violations === []) {
            $this->components->info('Configuração de produção conferida.');

            return self::SUCCESS;
        }

        foreach ($violations as $key) {
            $this->components->error("{$key->value} {$key->requirement()}.");
        }

        return self::FAILURE;
    }
}
