<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\DTOs\Ml\FeatureCompletenessData;
use App\DTOs\Ml\FeatureStoreBuildData;
use App\Exceptions\ClinicNotFoundException;
use App\Exceptions\ClinicOutsideFeatureStoreException;
use App\Services\Ml\FeatureStoreBuildService;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use InvalidArgumentException;

class BuildMlFeaturesCommand extends Command
{
    protected $signature = 'ml:build-features
        {--date= : Data de referência do snapshot (YYYY-MM-DD). Sem ela, o dia anterior}
        {--clinic= : Materializa só esta clínica, em vez da base inteira. Precisa ter a análise preditiva no plano e o acesso não bloqueado}
        {--stale-only : Só as clínicas cuja data vigente foi materializada numa feature_version diferente da atual}';

    protected $description = 'Materializa a feature store da análise preditiva na data de referência';

    public function handle(FeatureStoreBuildService $build): int
    {
        $featureDate = $this->resolveDate();

        if ($featureDate === null) {
            return self::FAILURE;
        }

        $clinic = $this->option('clinic');

        try {
            $result = $build->buildForDate(
                $featureDate,
                $clinic === null ? null : (string) $clinic,
                (bool) $this->option('stale-only'),
            );
        } catch (ClinicNotFoundException|ClinicOutsideFeatureStoreException $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        return $this->render($result);
    }

    /**
     * Sem `--date`, o alvo é o **dia anterior**: o job roda de madrugada, e o
     * próprio dia sairia pela metade.
     */
    private function resolveDate(): ?CarbonImmutable
    {
        $option = $this->option('date');

        if ($option === null) {
            return CarbonImmutable::yesterday()->startOfDay();
        }

        return $this->parseDate((string) $option);
    }

    /**
     * Null quando a data pedida não serve, já tendo explicado o motivo na saída.
     *
     * A comparação da volta ao texto original não é redundante com o formato:
     * o `createFromFormat` **transborda** em silêncio, e `2026-13-01` viraria
     * janeiro de 2027 em vez de erro. Sem o round-trip, o comando materializaria
     * uma data que ninguém pediu.
     */
    private function parseDate(string $raw): ?CarbonImmutable
    {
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

        foreach ($result->skippedClinicIds as $clinicId) {
            $this->components->twoColumnDetail($clinicId, sprintf('pulada: sem snapshot ou já na %s', config('ml.feature_version')));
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
