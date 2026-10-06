<?php

declare(strict_types=1);

use Ci\Sharding\TestCountEstimator;
use Ci\Sharding\TestWeights;
use Illuminate\Support\Facades\File;

beforeEach(function () {
    $this->dir = sys_get_temp_dir().'/ci-weights-'.bin2hex(random_bytes(6));
    File::ensureDirectoryExists($this->dir.'/tests');
});

afterEach(function () {
    File::deleteDirectory($this->dir);
});

test('monta os pesos somando a duração por arquivo dos logs TeamCity e os relê do JSON gravado', function () {
    $pestClass = "php_qn:///var/www/html/vendor/pestphp/pest/src/Factories/TestCaseFactory.php(170) : eval()|'d code::\\P\\Tests\\Unit\\Config\\CiWorkflowTest";
    $phpunitClass = 'php_qn:///var/www/html/tests/Unit/ExampleTest.php::\\Tests\\Unit\\ExampleTest';

    file_put_contents($this->dir.'/shard-1.teamcity', implode("\n", [
        "##teamcity[testCount count='4' flowId='11']",
        "##teamcity[testSuiteStarted name='P\\Tests\\Unit\\Config\\CiWorkflowTest' locationHint='{$pestClass}' flowId='12']",
        "##teamcity[testStarted name='test_a' locationHint='{$phpunitClass}::test_a' flowId='11']",
        "##teamcity[testStarted name='__pest_evaluable_x' locationHint='{$pestClass}::__pest_evaluable_x' flowId='12']",
        "##teamcity[testFinished name='test_a' duration='1500' flowId='11']",
        "##teamcity[testFailed name='__pest_evaluable_x' message='falhou' details='' duration='200' flowId='12']",
        "##teamcity[testFinished name='__pest_evaluable_x' duration='250' flowId='12']",
        "##teamcity[testStarted name='test_c' locationHint='{$phpunitClass}::test_c' flowId='11']",
        "##teamcity[testFinished name='test_c' duration='250' flowId='11']",
    ])."\n");
    file_put_contents($this->dir.'/shard-2.teamcity', implode("\n", [
        "##teamcity[testStarted name='test_b' locationHint='{$phpunitClass}::test_b' flowId='21']",
        "##teamcity[testFinished name='test_b' duration='500' flowId='21']",
    ])."\n");

    $json = TestWeights::fromTeamCityLogs([$this->dir.'/shard-1.teamcity', $this->dir.'/shard-2.teamcity'])->toJson();
    file_put_contents($this->dir.'/weights.json', $json);

    expect(json_decode($json, true))->toBe([
        'tests/Unit/Config/CiWorkflowTest.php' => 0.25,
        'tests/Unit/ExampleTest.php' => 2.25,
    ])
        ->and(TestWeights::fromJsonFile($this->dir.'/weights.json')->toJson())->toBe($json);
});

test('arquivo sem medição pesa a contagem estimada de testes vezes a média de segundos por teste medido', function () {
    file_put_contents($this->dir.'/tests/ATest.php', "<?php\nit('um', fn () => true);\nit('dois', fn () => true);\n");
    file_put_contents($this->dir.'/tests/BTest.php', "<?php\ntest('um', fn () => true);\ntest('dois', fn () => true);\n");
    file_put_contents($this->dir.'/tests/NovoTest.php', "<?php\nit('um', fn () => true);\ntest('dois', fn () => true);\nit('três', fn () => true);\n");
    file_put_contents($this->dir.'/weights.json', json_encode(['tests/ATest.php' => 4.0, 'tests/BTest.php' => 2.0]));

    $weights = TestWeights::fromJsonFile($this->dir.'/weights.json')
        ->forFiles(['tests/ATest.php', 'tests/BTest.php', 'tests/NovoTest.php'], new TestCountEstimator($this->dir));

    expect($weights)->toBe([
        'tests/ATest.php' => 4.0,
        'tests/BTest.php' => 2.0,
        'tests/NovoTest.php' => 4.5,
    ]);
});
