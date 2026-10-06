<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;

beforeEach(function () {
    $this->dir = sys_get_temp_dir().'/ci-plan-'.bin2hex(random_bytes(6));
    File::ensureDirectoryExists($this->dir.'/tests');
});

afterEach(function () {
    File::deleteDirectory($this->dir);
});

test('sem o arquivo de pesos o plano pesa cada arquivo pela contagem de testes, com mínimo de um', function () {
    file_put_contents($this->dir.'/phpunit.xml', '<phpunit><testsuites><testsuite name="All"><directory>tests</directory></testsuite></testsuites></phpunit>');
    file_put_contents($this->dir.'/tests/ATest.php', "<?php\nit('um', fn () => true);\ntest('dois', fn () => true);\nit('três', fn () => true);\n");
    file_put_contents($this->dir.'/tests/BTest.php', "<?php\nit('um', fn () => true);\n");
    file_put_contents($this->dir.'/tests/VazioTest.php', "<?php\n\$dataset = [1, 2];\n");

    $result = Process::path($this->dir)->run([
        PHP_BINARY, base_path('scripts/ci/shard.php'), 'plan',
        '--shards=2', '--weights='.$this->dir.'/inexistente.json', '--output='.$this->dir.'/plan.json',
    ]);

    expect($result->exitCode())->toBe(0, $result->errorOutput())
        ->and(json_decode((string) file_get_contents($this->dir.'/plan.json'), true))->toBe(['shards' => [
            ['number' => 1, 'weight' => 3.0, 'files' => ['tests/ATest.php']],
            ['number' => 2, 'weight' => 2.0, 'files' => ['tests/BTest.php', 'tests/VazioTest.php']],
        ]]);
});

test('o plano cria o diretório de saída que ainda não existe e grava o plano', function () {
    file_put_contents($this->dir.'/phpunit.xml', '<phpunit><testsuites><testsuite name="All"><directory>tests</directory></testsuite></testsuites></phpunit>');
    file_put_contents($this->dir.'/tests/ATest.php', "<?php\nit('um', fn () => true);\n");

    $result = Process::path($this->dir)->run([
        PHP_BINARY, base_path('scripts/ci/shard.php'), 'plan', '--shards=1', '--output=coverage/novo/plan.json',
    ]);

    expect($result->exitCode())->toBe(0, $result->errorOutput())
        ->and(json_decode((string) file_get_contents($this->dir.'/coverage/novo/plan.json'), true))->toBe(['shards' => [
            ['number' => 1, 'weight' => 1.0, 'files' => ['tests/ATest.php']],
        ]]);
});

test('com --configuration fora do diretório atual a contagem de testes lê os arquivos ao lado da configuração', function () {
    File::ensureDirectoryExists($this->dir.'/outro');
    file_put_contents($this->dir.'/phpunit.xml', '<phpunit><testsuites><testsuite name="All"><directory>tests</directory></testsuite></testsuites></phpunit>');
    file_put_contents($this->dir.'/tests/ATest.php', "<?php\nit('um', fn () => true);\ntest('dois', fn () => true);\n");

    $result = Process::path($this->dir.'/outro')->run([
        PHP_BINARY, base_path('scripts/ci/shard.php'), 'plan', '--shards=1',
        '--configuration='.$this->dir.'/phpunit.xml', '--output='.$this->dir.'/plan.json',
    ]);

    expect($result->exitCode())->toBe(0, $result->errorOutput())
        ->and(json_decode((string) file_get_contents($this->dir.'/plan.json'), true))->toBe(['shards' => [
            ['number' => 1, 'weight' => 2.0, 'files' => ['tests/ATest.php']],
        ]]);
});

test('a configuração da fatia pedida lista só os arquivos dela numa suíte com o número da fatia', function () {
    file_put_contents($this->dir.'/phpunit.xml', '<phpunit><testsuites><testsuite name="All"><directory>tests</directory></testsuite></testsuites></phpunit>');
    file_put_contents($this->dir.'/plan.json', json_encode(['shards' => [
        ['number' => 1, 'weight' => 1.0, 'files' => ['tests/ATest.php']],
        ['number' => 2, 'weight' => 1.0, 'files' => ['tests/BTest.php', 'tests/CTest.php']],
    ]]));

    $result = Process::path($this->dir)->run([
        PHP_BINARY, base_path('scripts/ci/shard.php'), 'config', '--plan=plan.json', '--shard=2', '--output=phpunit.shard.xml',
    ]);
    $configuration = simplexml_load_file($this->dir.'/phpunit.shard.xml');

    expect($result->exitCode())->toBe(0, $result->errorOutput())
        ->and(array_map('strval', $configuration->xpath('//testsuite/@name')))->toBe(['Shard 2'])
        ->and(array_map('strval', $configuration->xpath('//testsuite/file')))->toBe(['tests/BTest.php', 'tests/CTest.php']);
});

test('o :dataset sai com 1 e explica quando não consegue gravar a saída', function (array $arguments) {
    file_put_contents($this->dir.'/phpunit.xml', '<phpunit><testsuites><testsuite name="All"><directory>tests</directory></testsuite></testsuites></phpunit>');
    file_put_contents($this->dir.'/tests/ATest.php', "<?php\nit('um', fn () => true);\n");
    file_put_contents($this->dir.'/shard-1.teamcity', "##teamcity[testStarted name='test_a' locationHint='php_qn:///x/tests/ATest.php::\\\\Tests\\\\ATest::test_a' flowId='1']\n");
    file_put_contents($this->dir.'/arquivo', '');

    $result = Process::path($this->dir)->run([
        PHP_BINARY, base_path('scripts/ci/shard.php'), ...$arguments, '--output=arquivo/saida.json',
    ]);

    expect($result->exitCode())->toBe(1)
        ->and($result->errorOutput())->toContain('Não foi possível')
        ->and(file_exists($this->dir.'/arquivo/saida.json'))->toBeFalse();
})->with([
    'plan' => [['plan', '--shards=1']],
    'weights' => [['weights', 'shard-1.teamcity']],
]);

test('a configuração da fatia sai com 1 e explica quando o plano está malformado: :dataset', function (string $plan) {
    file_put_contents($this->dir.'/phpunit.xml', '<phpunit><testsuites><testsuite name="All"><directory>tests</directory></testsuite></testsuites></phpunit>');
    file_put_contents($this->dir.'/plan.json', $plan);

    $result = Process::path($this->dir)->run([
        PHP_BINARY, base_path('scripts/ci/shard.php'), 'config', '--plan=plan.json', '--shard=1', '--output=phpunit.shard.xml',
    ]);

    expect($result->exitCode())->toBe(1)
        ->and($result->errorOutput())->toContain('Plano de fatias')
        ->and(file_exists($this->dir.'/phpunit.shard.xml'))->toBeFalse();
})->with([
    'JSON inválido' => ['{"shards": ['],
    'sem a lista de fatias' => ['{"fatias": []}'],
    'fatia sem arquivos' => ['{"shards": [{"number": 1, "weight": 1.0}]}'],
    'arquivo que não é texto' => ['{"shards": [{"number": 1, "weight": 1.0, "files": [7]}]}'],
]);
