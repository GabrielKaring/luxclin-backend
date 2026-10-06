<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Process;

beforeEach(function () {
    $this->clover = tempnam(sys_get_temp_dir(), 'ci-clover-');
});

afterEach(function () {
    @unlink($this->clover);
});

test('o check de cobertura usa as linhas do projeto no clover e aprova a partir do piso: :dataset', function (int $executable, int $executed, int $exitCode) {
    $elements = $executable + 100;
    $coveredElements = $executed + 100;

    file_put_contents($this->clover, <<<XML
        <?xml version="1.0" encoding="UTF-8"?>
        <coverage generated="1">
          <project timestamp="1">
            <file name="/app/Foo.php">
              <metrics loc="10" ncloc="10" classes="1" methods="1" coveredmethods="0" conditionals="0" coveredconditionals="0" statements="10" coveredstatements="0" elements="11" coveredelements="0"/>
            </file>
            <metrics files="1" loc="20000" ncloc="20000" classes="10" methods="100" coveredmethods="100" conditionals="0" coveredconditionals="0" statements="{$executable}" coveredstatements="{$executed}" elements="{$elements}" coveredelements="{$coveredElements}"/>
          </project>
        </coverage>
        XML);

    $result = Process::run([PHP_BINARY, base_path('scripts/ci/coverage.php'), 'check', $this->clover, '--min=75']);

    expect($result->exitCode())->toBe($exitCode, $result->output().$result->errorOutput());
})->with([
    'exatamente 75,00% aprova' => [10000, 7500, 0],
    '74,99% reprova' => [10000, 7499, 1],
    'sem linha executável conta como 100%' => [0, 0, 0],
]);
