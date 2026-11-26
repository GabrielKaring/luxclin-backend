<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Repositories\Contracts\ClinicRepositoryInterface;
use App\Services\Ml\FeatureStoreBuildService;
use App\Support\Cnpj;
use Database\Seeders\MlDemoHistorySeeder;
use Illuminate\Console\Command;
use RuntimeException;

class SeedDemoMlHistoryCommand extends Command
{
    protected $signature = 'demo:seed-ml-history
        {document : CNPJ da clínica, com ou sem máscara}
        {--force : Grava sem pedir confirmação}';

    protected $description = 'Grava na clínica de demonstração um histórico sintético de atendimentos para a análise preditiva. Não tem como desfazer';

    public function handle(ClinicRepositoryInterface $clinics, FeatureStoreBuildService $featureStore, MlDemoHistorySeeder $seeder): int
    {
        $clinic = $clinics->findByDocument(Cnpj::normalize($this->argument('document')));

        if ($clinic === null) {
            $this->components->error('Nenhuma clínica com esse CNPJ.');

            return self::FAILURE;
        }

        if (! $featureStore->serves($clinic->id)) {
            $this->components->error("A clínica {$clinic->name} precisa da análise preditiva no plano e do acesso ativo. Conceda o Premium com billing:grant antes.");

            return self::FAILURE;
        }

        if (! $this->option('force') && ! $this->confirm("Gravar profissionais, procedimentos, pacientes e atendimentos sintéticos na clínica {$clinic->name} ({$clinic->id})? Não tem como desfazer.")) {
            $this->components->warn('Nada foi gravado.');

            return self::FAILURE;
        }

        try {
            $summary = $seeder->setContainer($this->laravel)->__invoke(['clinic' => $clinic]);
        } catch (RuntimeException $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        $this->components->info(sprintf(
            'Histórico sintético gravado na clínica %s (%s): %d pacientes, %d sem data de nascimento, %d atendimentos.',
            $clinic->name,
            $clinic->id,
            $summary['patients'],
            $summary['without_birth_date'],
            $summary['appointments'],
        ));
        $this->line("Próximo passo: php artisan ml:build-features --clinic={$clinic->id}");

        return self::SUCCESS;
    }
}
