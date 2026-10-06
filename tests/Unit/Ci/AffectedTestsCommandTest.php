<?php

declare(strict_types=1);

use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use SebastianBergmann\CodeCoverage\CodeCoverage;
use SebastianBergmann\CodeCoverage\Data\ProcessedCodeCoverageData;
use SebastianBergmann\CodeCoverage\Driver\PcovDriver;
use SebastianBergmann\CodeCoverage\Filter;
use SebastianBergmann\CodeCoverage\Report\PHP;

/**
 * @param  array<string, array<int, list<string>|null>>  $lineCoverage
 */
function writeAffectedCoverage(string $path, array $lineCoverage): void
{
    // Cobertura montada sem driver ativo: só a cobertura por linha é preenchida; a de função, a de caminho
    // e o registro de testes que o PHPUnit também serializa ficam vazios.
    $driver = (new ReflectionClass(PcovDriver::class))->newInstanceWithoutConstructor();
    $coverage = new CodeCoverage($driver, new Filter);
    $data = new ProcessedCodeCoverageData;
    $data->setLineCoverage($lineCoverage);
    $coverage->setData($data);

    (new PHP)->process($coverage, $path);
}

function runAffected(string $directory, string ...$arguments): ProcessResult
{
    return Process::path($directory)->run([PHP_BINARY, base_path('scripts/ci/affected.php'), ...$arguments]);
}

/**
 * @return list<string>
 */
function affectedConfigurationFiles(string $configuration): array
{
    return array_map('strval', simplexml_load_file($configuration)->xpath('//testsuite/file'));
}

beforeEach(function () {
    $this->dir = sys_get_temp_dir().'/ci-affected-'.bin2hex(random_bytes(6));

    foreach (['tests/Unit', 'tests/Feature', 'tests/Fora'] as $directory) {
        File::ensureDirectoryExists($this->dir.'/'.$directory);
    }

    file_put_contents($this->dir.'/phpunit.xml', '<phpunit><testsuites><testsuite name="Unit"><directory>tests/Unit</directory></testsuite><testsuite name="Feature"><directory>tests/Feature</directory></testsuite></testsuites></phpunit>');

    foreach (['tests/Unit/AlteradoTest.php', 'tests/Unit/SlotTest.php', 'tests/Feature/AgendaTest.php', 'tests/Feature/NaoAfetadoTest.php', 'tests/Fora/OutroTest.php'] as $test) {
        file_put_contents($this->dir.'/'.$test, "<?php\nit('um', fn () => true);\n");
    }
});

afterEach(function () {
    File::deleteDirectory($this->dir);
});

test('o mapa une os .cov em arquivo relativo à raiz com os arquivos de teste ordenados e sem repetição, independente da ordem dos .cov', function () {
    writeAffectedCoverage($this->dir.'/shard-1.cov', [
        '/srv/luxclin/app/Services/AgendaService.php' => [
            10 => ['P\Tests\Feature\Agenda\AgendaTest::__pest_evaluable_agenda_um', 'Tests\Unit\LegacyTest::test_slot'],
            11 => ['P\Tests\Feature\Agenda\AgendaTest::__pest_evaluable_agenda_dois'],
            12 => null,
            13 => [],
        ],
        '/srv/luxclin-outro/app/Fora.php' => [1 => ['P\Tests\Feature\ForaTest::__pest_evaluable_um']],
    ]);
    writeAffectedCoverage($this->dir.'/shard-2.cov', [
        '/srv/luxclin/app/Services/AgendaService.php' => [
            20 => ['P\Tests\Feature\Agenda\AgendaTest::__pest_evaluable_agenda_um', 'P\Tests\Unit\Agenda\SlotTest::__pest_evaluable_slot#0'],
        ],
        '/srv/luxclin/app/Models/Clinic.php' => [5 => ['P\Tests\Feature\ClinicTest::__pest_evaluable_um']],
    ]);

    $forward = runAffected($this->dir, 'map', '--output=mapa-1.json', '--root=/srv/luxclin', 'shard-1.cov', 'shard-2.cov');
    $backward = runAffected($this->dir, 'map', '--output=mapa-2.json', '--root=/srv/luxclin/', 'shard-2.cov', 'shard-1.cov');

    expect($forward->exitCode())->toBe(0, $forward->errorOutput())
        ->and($backward->exitCode())->toBe(0, $backward->errorOutput())
        ->and(json_decode((string) file_get_contents($this->dir.'/mapa-1.json'), true))->toBe([
            'app/Models/Clinic.php' => ['tests/Feature/ClinicTest.php'],
            'app/Services/AgendaService.php' => [
                'tests/Feature/Agenda/AgendaTest.php',
                'tests/Unit/Agenda/SlotTest.php',
                'tests/Unit/LegacyTest.php',
            ],
        ])
        ->and(file_get_contents($this->dir.'/mapa-2.json'))->toBe(file_get_contents($this->dir.'/mapa-1.json'));
});

test('o mapa sai com 1 e não grava nada quando nenhum arquivo coberto está sob a raiz', function () {
    writeAffectedCoverage($this->dir.'/shard-1.cov', [
        '/var/www/html/app/Models/Clinic.php' => [5 => ['P\Tests\Feature\ClinicTest::__pest_evaluable_um']],
    ]);

    $result = runAffected($this->dir, 'map', '--output=mapa.json', '--root=/srv/luxclin', 'shard-1.cov');

    expect($result->exitCode())->toBe(1)
        ->and($result->errorOutput())->toContain('/srv/luxclin')
        ->and(file_exists($this->dir.'/mapa.json'))->toBeFalse();
});

test('a seleção relê o mapa gravado e junta numa suíte Affected os testes alterados aos mapeados para o app alterado, só os que estão na suíte, listando o PHP fora do mapa', function () {
    writeAffectedCoverage($this->dir.'/shard-1.cov', [
        $this->dir.'/app/Services/AgendaService.php' => [
            7 => [
                'P\Tests\Feature\AgendaTest::__pest_evaluable_agenda',
                'P\Tests\Unit\SlotTest::__pest_evaluable_slot',
                'P\Tests\Feature\DeletadoTest::__pest_evaluable_deletado',
                'P\Tests\Fora\OutroTest::__pest_evaluable_outro',
            ],
        ],
        $this->dir.'/app/Models/Clinic.php' => [5 => ['P\Tests\Feature\NaoAfetadoTest::__pest_evaluable_um']],
    ]);
    file_put_contents($this->dir.'/changed.txt', implode("\n", [
        'tests/Unit/AlteradoTest.php',
        'app/Services/AgendaService.php',
        'tests/Fora/OutroTest.php',
        'app/Novo.php',
        'README.md',
    ])."\n");

    $map = runAffected($this->dir, 'map', '--output=coverage/mapa.json', '--root='.$this->dir, 'shard-1.cov');
    $result = runAffected($this->dir, 'select', '--map=coverage/mapa.json', '--changed=changed.txt', '--output=phpunit.affected.xml');

    expect($map->exitCode())->toBe(0, $map->errorOutput())
        ->and($result->exitCode())->toBe(0, $result->errorOutput())
        ->and(affectedConfigurationFiles($this->dir.'/phpunit.affected.xml'))->toEqualCanonicalizing([
            'tests/Feature/AgendaTest.php',
            'tests/Unit/AlteradoTest.php',
            'tests/Unit/SlotTest.php',
        ])
        ->and(array_map('strval', simplexml_load_file($this->dir.'/phpunit.affected.xml')->xpath('//testsuite/@name')))->toBe(['Affected'])
        ->and($result->output())->toMatch('/::notice::Fora do mapa de testes:.*app\/Novo\.php/')
        ->and($result->output())->not->toContain('README.md');
});

test('a seleção sai com 0, avisa e apaga a configuração antiga quando não há o que selecionar: :dataset', function (array $changed, bool $withMap) {
    if ($withMap) {
        file_put_contents($this->dir.'/mapa.json', json_encode(['app/Services/AgendaService.php' => ['tests/Feature/AgendaTest.php']]));
    }

    file_put_contents($this->dir.'/phpunit.affected.xml', '<phpunit/>');
    file_put_contents($this->dir.'/changed.txt', implode("\n", $changed)."\n");

    $result = runAffected($this->dir, 'select', '--map=mapa.json', '--changed=changed.txt', '--output=phpunit.affected.xml');

    expect($result->exitCode())->toBe(0, $result->errorOutput())
        ->and($result->output())->toContain('::notice::Sem seleção')
        ->and(file_exists($this->dir.'/phpunit.affected.xml'))->toBeFalse();
})->with([
    'sem mapa' => [['app/Services/AgendaService.php'], false],
    'config/' => [['app/Services/AgendaService.php', 'config/auth.php'], true],
    'database/' => [['app/Services/AgendaService.php', 'database/migrations/2025_01_01_000000_create_rooms_table.php'], true],
    'routes/' => [['app/Services/AgendaService.php', 'routes/api/portal.php'], true],
    'bootstrap/' => [['app/Services/AgendaService.php', 'bootstrap/app.php'], true],
    'composer.*' => [['app/Services/AgendaService.php', 'composer.lock'], true],
    'phpunit*.xml' => [['app/Services/AgendaService.php', 'phpunit.financial.xml'], true],
    'tests/TestCase.php' => [['app/Services/AgendaService.php', 'tests/TestCase.php'], true],
    'tests/Pest.php' => [['app/Services/AgendaService.php', 'tests/Pest.php'], true],
    'tests/Support/' => [['app/Services/AgendaService.php', 'tests/Support/FakeMxResolver.php'], true],
    'lang/' => [['app/Services/AgendaService.php', 'lang/pt_BR/validation.php'], true],
    '.env.example' => [['app/Services/AgendaService.php', '.env.example'], true],
    'seleção vazia' => [['app/Novo.php', 'README.md'], true],
]);

test('o script sai com 1 e explica o uso errado ou o mapa malformado: :dataset', function (array $arguments, ?string $map, string $message) {
    if ($map !== null) {
        file_put_contents($this->dir.'/mapa.json', $map);
    }

    file_put_contents($this->dir.'/changed.txt', "app/Services/AgendaService.php\n");

    $result = runAffected($this->dir, ...$arguments);

    expect($result->exitCode())->toBe(1)
        ->and($result->errorOutput())->toContain($message)
        ->and(file_exists($this->dir.'/phpunit.affected.xml'))->toBeFalse()
        ->and(file_exists($this->dir.'/saida.json'))->toBeFalse();
})->with([
    'map sem arquivo .cov' => [['map', '--output=saida.json'], null, '.cov'],
    'select sem a lista de alterados' => [['select', '--map=mapa.json', '--output=phpunit.affected.xml'], '{}', '--changed'],
    'mapa com JSON inválido' => [['select', '--map=mapa.json', '--changed=changed.txt', '--output=phpunit.affected.xml'], '{"app/A.php": [', 'Mapa de testes'],
    'mapa que é lista e não objeto' => [['select', '--map=mapa.json', '--changed=changed.txt', '--output=phpunit.affected.xml'], '["tests/Unit/SlotTest.php"]', 'Mapa de testes'],
    'mapa com teste que não é texto' => [['select', '--map=mapa.json', '--changed=changed.txt', '--output=phpunit.affected.xml'], '{"app/Services/AgendaService.php": [7]}', 'Mapa de testes'],
]);
