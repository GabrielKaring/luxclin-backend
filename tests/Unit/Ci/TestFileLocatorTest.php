<?php

declare(strict_types=1);

use Ci\Sharding\TestFileLocator;
use Illuminate\Support\Facades\File;

beforeEach(function () {
    $this->dir = sys_get_temp_dir().'/ci-locator-'.bin2hex(random_bytes(6));
    File::ensureDirectoryExists($this->dir.'/tests/Unit/Sub');
});

afterEach(function () {
    File::deleteDirectory($this->dir);
});

test('lista os arquivos *Test.php dos diretórios e os arquivos avulsos de todas as testsuites', function () {
    foreach (['tests/Unit/FooTest.php', 'tests/Unit/Sub/BarTest.php', 'tests/Unit/Helpers.php', 'tests/Standalone.php'] as $file) {
        file_put_contents($this->dir.'/'.$file, "<?php\n");
    }
    file_put_contents($this->dir.'/phpunit.xml', <<<'XML'
        <phpunit>
            <testsuites>
                <testsuite name="Unit"><directory>tests/Unit</directory></testsuite>
                <testsuite name="Avulso"><file>tests/Standalone.php</file></testsuite>
            </testsuites>
        </phpunit>
        XML);

    expect((new TestFileLocator($this->dir.'/phpunit.xml'))->locate())->toEqualCanonicalizing([
        'tests/Unit/FooTest.php',
        'tests/Unit/Sub/BarTest.php',
        'tests/Standalone.php',
    ]);
});
