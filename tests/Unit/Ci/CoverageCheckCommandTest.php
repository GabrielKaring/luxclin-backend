<?php

declare(strict_types=1);

use Illuminate\Contracts\Process\ProcessResult;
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

function sliceCloverFile(string $root, string $relative, int $executable, int $executed): string
{
    return <<<XML
            <file name="{$root}/{$relative}">
              <metrics loc="10" ncloc="10" classes="1" methods="1" coveredmethods="0" conditionals="0" coveredconditionals="0" statements="{$executable}" coveredstatements="{$executed}" elements="{$executable}" coveredelements="{$executed}"/>
            </file>
        XML;
}

function writeSliceClover(string $path, string $files): void
{
    file_put_contents($path, <<<XML
        <?xml version="1.0" encoding="UTF-8"?>
        <coverage generated="1">
          <project timestamp="1">
        {$files}
            <metrics files="1" loc="1000" ncloc="1000" classes="1" methods="1" coveredmethods="0" conditionals="0" coveredconditionals="0" statements="1000" coveredstatements="0" elements="1000" coveredelements="0"/>
          </project>
        </coverage>
        XML);
}

function runSliceCheck(string $clover, string $source, string $minimum = '90'): ProcessResult
{
    return Process::run([PHP_BINARY, base_path('scripts/ci/coverage.php'), 'check', $clover, "--min={$minimum}", "--source={$source}"]);
}

describe('com --source', function () {
    beforeEach(function () {
        $this->root = sys_get_temp_dir().'/ci-slice-'.bin2hex(random_bytes(6));
        mkdir($this->root);
        $this->root = (string) realpath($this->root);
        $this->source = $this->root.'/phpunit.slice.xml';

        file_put_contents($this->source, <<<'XML'
            <?xml version="1.0" encoding="UTF-8"?>
            <phpunit>
                <source>
                    <include>
                        <directory>app/Services/Appointment</directory>
                        <directory suffix="Controller.php">app/Http/Controllers</directory>
                        <file>app/Models/Appointment.php</file>
                    </include>
                </source>
            </phpunit>
            XML);
    });

    afterEach(function () {
        @unlink($this->source);
        @rmdir($this->root);
    });

    test('mede só os arquivos do clover que casam com o recorte, pelo caminho relativo ao diretório do xml: :dataset', function (int $executed, int $exitCode) {
        writeSliceClover($this->clover, implode("\n", [
            sliceCloverFile($this->root, 'app/Services/Appointment/BookingService.php', 10, $executed),
            sliceCloverFile($this->root, 'app/Http/Controllers/AppointmentController.php', 5, 5),
            sliceCloverFile($this->root, 'app/Models/Appointment.php', 5, 5),
            sliceCloverFile($this->root, 'app/Services/AppointmentReminder/ReminderService.php', 100, 0),
            sliceCloverFile($this->root, 'app/Http/Controllers/Concerns/Paginates.php', 100, 0),
            sliceCloverFile($this->root, 'app/Models/Commission.php', 100, 0),
            sliceCloverFile('/elsewhere', 'app/Services/Appointment/BookingService.php', 100, 0),
        ]));

        $result = runSliceCheck($this->clover, $this->source);

        expect($result->exitCode())->toBe($exitCode, $result->output().$result->errorOutput());
    })->with([
        '90,00% no recorte aprova' => [8, 0],
        '85,00% no recorte reprova' => [7, 1],
    ]);

    test('abaixo do piso reprova dizendo o recorte, o valor medido e o piso', function () {
        writeSliceClover($this->clover, implode("\n", [
            sliceCloverFile($this->root, 'app/Services/Appointment/BookingService.php', 4, 4),
            sliceCloverFile($this->root, 'app/Http/Controllers/AppointmentController.php', 4, 4),
            sliceCloverFile($this->root, 'app/Models/Appointment.php', 8, 4),
        ]));

        $result = runSliceCheck($this->clover, $this->source);

        expect($result->exitCode())->toBe(1)
            ->and($result->errorOutput())->toContain($this->source)->toContain('75.00%')->toContain('piso 90%');
    });

    test('item do recorte ausente do clover gera aviso ::warning:: no stderr sem mudar o resultado', function () {
        writeSliceClover($this->clover, sliceCloverFile($this->root, 'app/Services/Appointment/BookingService.php', 10, 10));

        $result = runSliceCheck($this->clover, $this->source);

        expect($result->exitCode())->toBe(0, $result->errorOutput())
            ->and($result->errorOutput())->toMatch('#^::warning::app/Models/Appointment\.php #m')->toMatch('#^::warning::app/Http/Controllers/? #m')
            ->not->toContain('app/Services/Appointment/');
    });

    test('nenhum arquivo do clover no recorte reprova em vez de aprovar calado', function () {
        writeSliceClover($this->clover, sliceCloverFile($this->root, 'app/Models/Commission.php', 10, 10));

        $result = runSliceCheck($this->clover, $this->source, '0');

        expect($result->exitCode())->toBe(1)
            ->and($result->errorOutput())->toContain('Nenhum arquivo');
    });

    test('recorte inutilizável reprova: :dataset', function (string $configuration) {
        writeSliceClover($this->clover, sliceCloverFile($this->root, 'app/Models/Appointment.php', 10, 10));
        file_put_contents($this->source, $configuration);

        $result = runSliceCheck($this->clover, $configuration === '' ? '' : $this->source, '0');

        expect($result->exitCode())->toBe(1, $result->output());
    })->with([
        '--source vazio' => [''],
        'xml sem <source><include>' => ['<?xml version="1.0"?><phpunit><source><exclude><directory>app</directory></exclude></source></phpunit>'],
    ]);
});
