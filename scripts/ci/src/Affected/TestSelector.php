<?php

declare(strict_types=1);

namespace Ci\Affected;

// Mudança nestes caminhos alcança testes que o mapa por linha coberta não liga a ela.
final readonly class TestSelector
{
    private const SUITE_WIDE_PATTERNS = [
        'config/*',
        'database/*',
        'routes/*',
        'bootstrap/*',
        'lang/*',
        'composer.*',
        '.env.example',
        'phpunit*.xml',
        'tests/TestCase.php',
        'tests/Pest.php',
        'tests/Support/*',
    ];

    /**
     * @param  list<string>  $suiteFiles
     */
    public function __construct(
        private TestMap $map,
        private array $suiteFiles,
    ) {}

    /**
     * @param  list<string>  $changedFiles
     */
    public function select(array $changedFiles): Selection
    {
        $suiteWide = array_values(array_filter($changedFiles, self::reachesWholeSuite(...)));

        if ($suiteWide !== []) {
            return Selection::fallback('o PR altera '.implode(', ', $suiteWide));
        }

        $suite = array_flip($this->suiteFiles);
        $selected = [];
        $unmapped = [];

        foreach ($changedFiles as $file) {
            if (isset($suite[$file])) {
                $selected[$file] = true;

                continue;
            }

            if (! $this->map->covers($file)) {
                if (str_ends_with($file, '.php')) {
                    $unmapped[] = $file;
                }

                continue;
            }

            foreach ($this->map->testsFor($file) as $test) {
                if (isset($suite[$test])) {
                    $selected[$test] = true;
                }
            }
        }

        $tests = array_keys($selected);
        sort($tests);

        if ($tests === []) {
            return Selection::fallback('nenhum teste ligado aos arquivos alterados', $unmapped);
        }

        return Selection::of($tests, $unmapped);
    }

    private static function reachesWholeSuite(string $file): bool
    {
        foreach (self::SUITE_WIDE_PATTERNS as $pattern) {
            if (fnmatch($pattern, $file)) {
                return true;
            }
        }

        return false;
    }
}
