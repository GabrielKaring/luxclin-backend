<?php

declare(strict_types=1);

use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;

const VERIFY_PEST_CLASS = "php_qn:///var/www/html/vendor/pestphp/pest/src/Factories/TestCaseFactory.php(170) : eval()|'d code::\\P\\Tests\\Unit\\BTest";
const VERIFY_PHPUNIT_CLASS = 'php_qn:///var/www/html/tests/Unit/ATest.php::\\Tests\\Unit\\ATest';
const VERIFY_OTHER_CLASS = 'php_qn:///var/www/html/tests/Unit/CTest.php::\\Tests\\Unit\\CTest';

beforeEach(function () {
    $this->dir = sys_get_temp_dir().'/ci-verify-'.bin2hex(random_bytes(6));
    File::ensureDirectoryExists($this->dir.'/tests/Unit');
    file_put_contents($this->dir.'/phpunit.xml', '<phpunit><testsuites><testsuite name="All"><directory>tests</directory></testsuite></testsuites></phpunit>');

    foreach (['ATest', 'BTest', 'CTest'] as $name) {
        file_put_contents("{$this->dir}/tests/Unit/{$name}.php", "<?php\nit('um', fn () => true);\n");
    }
});

afterEach(function () {
    File::deleteDirectory($this->dir);
});

function writeTeamCityLog(string $path, array $startedLocations): void
{
    $lines = array_map(
        fn (array $started): string => "##teamcity[testStarted name='t' locationHint='{$started[0]}::t' flowId='{$started[1]}']",
        $startedLocations,
    );

    file_put_contents($path, implode("\n", $lines)."\n");
}

function runVerify(string $dir, string ...$logs): ProcessResult
{
    return Process::path($dir)->run([PHP_BINARY, base_path('scripts/ci/shard.php'), 'verify', '--configuration=phpunit.xml', ...$logs]);
}

test('aprova quando cada arquivo da suíte começou em exatamente um log, mesmo com vários testes do arquivo e processos intercalados', function () {
    writeTeamCityLog($this->dir.'/shard-1.teamcity', [
        [VERIFY_PHPUNIT_CLASS, '11'],
        [VERIFY_PEST_CLASS, '12'],
        [VERIFY_PHPUNIT_CLASS, '11'],
        [VERIFY_PEST_CLASS, '12'],
    ]);
    writeTeamCityLog($this->dir.'/shard-2.teamcity', [[VERIFY_OTHER_CLASS, '21']]);

    $result = runVerify($this->dir, 'shard-1.teamcity', 'shard-2.teamcity');

    expect($result->exitCode())->toBe(0, $result->errorOutput());
});

test('reprova com ::error:: listando o arquivo da suíte que não começou em nenhum log', function () {
    writeTeamCityLog($this->dir.'/shard-1.teamcity', [[VERIFY_PHPUNIT_CLASS, '11'], [VERIFY_PEST_CLASS, '12']]);

    $result = runVerify($this->dir, 'shard-1.teamcity');

    expect($result->exitCode())->toBe(1)
        ->and($result->errorOutput())->toStartWith('::error::')->toContain('tests/Unit/CTest.php')
        ->not->toContain('tests/Unit/ATest.php')->not->toContain('tests/Unit/BTest.php');
});

test('reprova com ::error:: listando o arquivo que começou em dois logs e os logs em que rodou', function () {
    writeTeamCityLog($this->dir.'/shard-1.teamcity', [[VERIFY_PHPUNIT_CLASS, '11'], [VERIFY_PEST_CLASS, '12']]);
    writeTeamCityLog($this->dir.'/shard-2.teamcity', [[VERIFY_OTHER_CLASS, '21'], [VERIFY_PHPUNIT_CLASS, '22']]);

    $result = runVerify($this->dir, 'shard-1.teamcity', 'shard-2.teamcity');

    expect($result->exitCode())->toBe(1)
        ->and($result->errorOutput())->toStartWith('::error::')
        ->toContain('tests/Unit/ATest.php (shard-1.teamcity, shard-2.teamcity)')
        ->not->toContain('tests/Unit/BTest.php')->not->toContain('tests/Unit/CTest.php');
});
