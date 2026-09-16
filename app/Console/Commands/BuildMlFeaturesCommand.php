<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\DTOs\Ml\FeatureCompletenessData;
use App\DTOs\Ml\FeatureStoreBuildData;
use App\Exceptions\ClinicNotFoundException;
use App\Services\Ml\FeatureStoreBuildService;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use InvalidArgumentException;

class BuildMlFeaturesCommand extends Command
{
    protected $signature = 'ml:build-features
        {--date= : Data de referência do snapshot (YYYY-MM-DD). Sem ela, o dia anterior}
        {--clinic= : Materializa só esta clínica, em vez da base inteira}';

    protected $description = 'Materializa a feature store da análise preditiva na data de referência';

    public function handle(FeatureStoreBuildService $build): int
    {
        $featureDate = $this->resolveDate();

        if ($featureDate === null) {
            return self::FAILURE;
        }

        $clinic = $this->option('clinic');

        try {
            $result = $build->buildForDate($featureDate, $clinic === null ? null : (string) $clinic);
        } catch (ClinicNotFoundException $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        return $this->render($result);
    }

    private function resolveDate(): ?CarbonImmutable
    {
        $option = $this->option('date');

        if ($option === null) {
            return CarbonImmutable::yesterday()->startOfDay();
        }

        $raw = (string) $option;

        try {
            $date = CarbonImmutable::createFromFormat('!Y-m-d', $raw);
        } catch (InvalidArgumentException) {
            $date = null;
        }

        if (! $date instanceof CarbonImmutable || $date->format('Y-m-d') !== $raw) {
            $this->components->error('Data inválida: use o formato YYYY-MM-DD.');

            return null;
        }

        if ($date->greaterThan(CarbonImmutable::today())) {
            $this->components->error('Data futura não tem histórico para materializar.');

            return null;
        }

        return $date;
    }

    private function render(FeatureStoreBuildData $result): int
    {
        foreach ($result->outcomes as $clinicId => $measure) {
            $this->components->twoColumnDetail($clinicId, $this->describe($measure));
        }

        $broken = $result->brokenClinicIds();

        if ($broken !== []) {
            $this->components->error(sprintf(
                'Completude abaixo de %s em %d clínica(s): %s.',
                $result->threshold,
                count($broken),
                implode(', ', $broken),
            ));

            return self::FAILURE;
        }

        $this->components->info(sprintf(
            '%d clínica(s) materializada(s) em %s.',
            $result->clinicsCount(),
            $result->featureDate->toDateString(),
        ));

        return self::SUCCESS;
    }

    private function describe(FeatureCompletenessData $measure): string
    {
        $fraction = $measure->fraction();

        if ($fraction === null) {
            return sprintf('%d cliente(s) sem histórico suficiente, nada a medir', $measure->skippedClients);
        }

        return sprintf('%d cliente(s), completude %s', $measure->measuredClients, $fraction);
    }
}
