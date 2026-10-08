<?php

declare(strict_types=1);

namespace Ci\Sharding;

// Cada fatia monta o próprio plano a partir dos pesos em cache. Se um push na develop salvar pesos novos no
// meio da rodada, duas fatias podem repartir de jeitos diferentes: arquivo que não rodou em nenhuma, ou rodou
// em duas.
final readonly class ShardRunCheck
{
    /**
     * @param  list<string>  $missing
     * @param  array<string, list<string>>  $duplicated  arquivo → logs em que rodou
     */
    private function __construct(public array $missing, public array $duplicated) {}

    /**
     * @param  list<string>  $suiteFiles
     * @param  list<string>  $logs
     */
    public static function of(array $suiteFiles, array $logs): self
    {
        $parser = new TeamCityLog;
        $logsByFile = [];

        foreach ($logs as $log) {
            foreach ($parser->filesStarted($log) as $file) {
                $logsByFile[$file][] = $log;
            }
        }

        $missing = array_values(array_filter($suiteFiles, fn (string $file): bool => ! isset($logsByFile[$file])));
        $duplicated = array_filter(
            array_intersect_key($logsByFile, array_flip($suiteFiles)),
            fn (array $fileLogs): bool => count($fileLogs) > 1,
        );
        ksort($duplicated);

        return new self($missing, $duplicated);
    }

    public function passes(): bool
    {
        return $this->missing === [] && $this->duplicated === [];
    }
}
