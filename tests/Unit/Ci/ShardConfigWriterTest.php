<?php

declare(strict_types=1);

use Ci\Sharding\ShardConfigWriter;
use Illuminate\Support\Facades\File;

const CI_BASE_PHPUNIT = <<<'XML'
    <?xml version="1.0" encoding="UTF-8"?>
    <phpunit xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" bootstrap="vendor/autoload.php" colors="true">
        <testsuites>
            <testsuite name="Unit"><directory>tests/Unit</directory></testsuite>
            <testsuite name="Feature"><directory>tests/Feature</directory></testsuite>
        </testsuites>
        <source><include><directory>app</directory></include></source>
        <php>
            <env name="APP_ENV" value="testing"/>
            <env name="DB_DATABASE" value="testing"/>
        </php>
    </phpunit>
    XML;

beforeEach(function () {
    $this->dir = sys_get_temp_dir().'/ci-writer-'.bin2hex(random_bytes(6));
    File::ensureDirectoryExists($this->dir.'/outro');
    file_put_contents($this->dir.'/phpunit.xml', CI_BASE_PHPUNIT);
    $this->files = ['tests/Feature/ATest.php', 'tests/Unit/BTest.php'];
});

afterEach(function () {
    File::deleteDirectory($this->dir);
});

test('a configuração gerada troca as testsuites por uma só, com o nome pedido e os arquivos dados, e mantém atributos, <source> e <php><env> da base', function () {
    (new ShardConfigWriter)->write($this->dir.'/phpunit.xml', 'Affected', $this->files, $this->dir.'/phpunit.shard.xml');

    $base = simplexml_load_string(CI_BASE_PHPUNIT);
    $shard = simplexml_load_file($this->dir.'/phpunit.shard.xml');

    expect(array_map('strval', iterator_to_array($shard->attributes())))->toBe(array_map('strval', iterator_to_array($base->attributes())))
        ->and(json_encode($shard->source))->toBe(json_encode($base->source))
        ->and(json_encode($shard->php))->toBe(json_encode($base->php))
        ->and($shard->testsuites->testsuite)->toHaveCount(1)
        ->and((string) $shard->testsuites->testsuite['name'])->toBe('Affected')
        ->and(array_map('strval', $shard->xpath('/phpunit/testsuites/testsuite/*')))->toBe($this->files)
        ->and($shard->xpath('/phpunit/testsuites/testsuite/directory'))->toBe([]);
});

test('recusa gravar a configuração gerada fora do diretório da configuração base', function () {
    $output = $this->dir.'/outro/phpunit.shard.xml';

    expect(fn () => (new ShardConfigWriter)->write($this->dir.'/phpunit.xml', 'Affected', $this->files, $output))
        ->toThrow(InvalidArgumentException::class)
        ->and(file_exists($output))->toBeFalse();
});
