<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Observability\FailedJobPiiScrubService;
use Illuminate\Console\Command;

class ScrubFailedJobsPiiCommand extends Command
{
    protected $signature = 'failed-jobs:scrub-pii {--dry-run : Só conta as linhas que mudariam, sem gravar}';

    protected $description = 'Filtra o dado pessoal da coluna exception das linhas já gravadas no failed_jobs, sem apagar nenhuma';

    public function handle(FailedJobPiiScrubService $scrubber): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $changed = $scrubber->scrub($dryRun);

        $this->components->info(sprintf(
            $dryRun ? '%d linha(s) do failed_jobs seriam filtrada(s); nada foi gravado.' : '%d linha(s) do failed_jobs filtrada(s).',
            $changed,
        ));

        return self::SUCCESS;
    }
}
