<?php

declare(strict_types=1);

use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;

const SLOWEST_A_CLASS = 'php_qn:///var/www/html/tests/Unit/ATest.php::\\Tests\\Unit\\ATest';
const SLOWEST_B_CLASS = "php_qn:///var/www/html/vendor/pestphp/pest/src/Factories/TestCaseFactory.php(170) : eval()|'d code::\\P\\Tests\\Unit\\BTest";
const SLOWEST_C_CLASS = 'php_qn:///var/www/html/tests/Unit/CTest.php::\\Tests\\Unit\\CTest';
const SLOWEST_D_CLASS = 'php_qn:///var/www/html/tests/Unit/DTest.php::\\Tests\\Unit\\DTest';

beforeEach(function () {
    $this->dir = sys_get_temp_dir().'/ci-slowest-'.bin2hex(random_bytes(6));
    File::ensureDirectoryExists($this->dir);
});

afterEach(function () {
    File::deleteDirectory($this->dir);
});

function runSlowest(string $dir, string ...$arguments): ProcessResult
{
    return Process::path($dir)->run([PHP_BINARY, base_path('scripts/ci/shard.php'), 'slowest', ...$arguments]);
}

function slowestRows(string $markdown): array
{
    return array_values(preg_grep('/^\| \d+ \|/', explode("\n", $markdown)));
}

test('ranqueia os arquivos pela soma de segundos de todos os logs, desempata pelo caminho e corta no --top, contando só os testes concluídos com duração', function () {
    file_put_contents($this->dir.'/shard-1.teamcity', implode("\n", [
        "##teamcity[testStarted name='a1' locationHint='".SLOWEST_A_CLASS."::a1' flowId='11']",
        "##teamcity[testStarted name='b1' locationHint='".SLOWEST_B_CLASS."::b1' flowId='12']",
        "##teamcity[testFinished name='a1' duration='1000' flowId='11']",
        "##teamcity[testFailed name='b1' message='falhou' details='' duration='300' flowId='12']",
        "##teamcity[testFinished name='b1' duration='300' flowId='12']",
        "##teamcity[testStarted name='c1' locationHint='".SLOWEST_C_CLASS."::c1' flowId='11']",
        "##teamcity[testStarted name='b2' locationHint='".SLOWEST_B_CLASS."::b2' flowId='12']",
        "##teamcity[testFinished name='b2' duration='700' flowId='12']",
        "##teamcity[testFinished name='c1' duration='1000' flowId='11']",
        "##teamcity[testStarted name='c2' locationHint='".SLOWEST_C_CLASS."::c2' flowId='11']",
        "##teamcity[testFinished name='c2' flowId='11']",
    ])."\n");
    file_put_contents($this->dir.'/shard-2.teamcity', implode("\n", [
        "##teamcity[testStarted name='a2' locationHint='".SLOWEST_A_CLASS."::a2' flowId='21']",
        "##teamcity[testFinished name='a2' duration='1500' flowId='21']",
        "##teamcity[testStarted name='d1' locationHint='".SLOWEST_D_CLASS."::d1' flowId='21']",
        "##teamcity[testFinished name='d1' duration='200' flowId='21']",
    ])."\n");

    $result = runSlowest($this->dir, '--top=3', 'shard-1.teamcity', 'shard-2.teamcity');

    expect($result->exitCode())->toBe(0, $result->errorOutput())
        ->and(slowestRows($result->output()))->toBe([
            '| 1 | `tests/Unit/ATest.php` | 2 | 2.50 |',
            '| 2 | `tests/Unit/BTest.php` | 2 | 1.00 |',
            '| 3 | `tests/Unit/CTest.php` | 1 | 1.00 |',
        ])
        ->and($result->output())->toContain('4.70 s')->toContain('6 testes')->toContain('4 arquivos');
});

test('sai com 1 sem escrever nada no resumo quando :dataset', function (array $arguments) {
    file_put_contents($this->dir.'/shard-1.teamcity', '');

    $result = runSlowest($this->dir, ...$arguments);

    expect($result->exitCode())->toBe(1)
        ->and($result->output())->toBe('')
        ->and($result->errorOutput())->toContain('Uso:');
})->with([
    'nenhum log é informado' => [['--top=30']],
    'falta o --top' => [['shard-1.teamcity']],
    'o --top é zero' => [['--top=0', 'shard-1.teamcity']],
    'o log não existe' => [['--top=30', 'inexistente.teamcity']],
]);

test('escreve só o aviso, sem tabela, e sai com 0 quando nenhum log tem teste concluído', function () {
    file_put_contents($this->dir.'/shard-1.teamcity', '');
    file_put_contents($this->dir.'/shard-2.teamcity', "##teamcity[testStarted name='a1' locationHint='".SLOWEST_A_CLASS."::a1' flowId='11']\n");

    $result = runSlowest($this->dir, '--top=30', 'shard-1.teamcity', 'shard-2.teamcity');

    expect($result->exitCode())->toBe(0, $result->errorOutput())
        ->and($result->output())->toBe("### Nenhum teste concluído no log\n");
});
