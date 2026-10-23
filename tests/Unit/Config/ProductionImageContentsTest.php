<?php

declare(strict_types=1);

use Symfony\Component\Finder\Finder;

const DEV_ONLY_PACKAGES = [
    'knuckleswtf/scribe',
    'laravel/sail',
    'fakerphp/faker',
    'pestphp/pest',
    'mockery/mockery',
    'nunomaduro/collision',
    'laravel/pint',
    'laravel/pail',
];

const PRODUCTION_SEEDERS = ['PassportSeeder', 'RolesAndPermissionsSeeder', 'BillingPriceSeeder'];

function dockerignorePatternToRegex(string $pattern): string
{
    $regex = '';
    $length = strlen($pattern);

    for ($i = 0; $i < $length; $i++) {
        $char = $pattern[$i];

        if ($char === '*' && ($pattern[$i + 1] ?? '') === '*') {
            $i++;

            if (($pattern[$i + 1] ?? '') === '/') {
                $i++;
                $regex .= '(?:.*/)?';
            } else {
                $regex .= '.*';
            }
        } elseif ($char === '*') {
            $regex .= '[^/]*';
        } elseif ($char === '?') {
            $regex .= '[^/]';
        } else {
            $regex .= preg_quote($char, '#');
        }
    }

    return '#^'.$regex.'$#';
}

/**
 * Modelo do .dockerignore do Docker: o último padrão que casa com o caminho ou com um diretório pai decide,
 * e `!` reinclui. Não reproduz classes de caractere (`[...]`) nem escapes com barra invertida, que o
 * .dockerignore deste repositório não usa.
 */
function excludedFromImageContext(string $relativePath): bool
{
    static $rules = null;

    $rules ??= array_values(array_filter(array_map(function (string $line): ?array {
        $line = trim($line);

        if ($line === '' || str_starts_with($line, '#')) {
            return null;
        }

        $negated = str_starts_with($line, '!');
        $pattern = trim(ltrim($negated ? substr($line, 1) : $line, '/'), '/');

        return ['regex' => dockerignorePatternToRegex($pattern), 'negated' => $negated];
    }, file(base_path('.dockerignore')))));

    $segments = explode('/', $relativePath);
    $candidates = [];

    foreach (array_keys($segments) as $index) {
        $candidates[] = implode('/', array_slice($segments, 0, $index + 1));
    }

    $excluded = false;

    foreach ($rules as $rule) {
        foreach ($candidates as $candidate) {
            if (preg_match($rule['regex'], $candidate) === 1) {
                $excluded = ! $rule['negated'];

                break;
            }
        }
    }

    return $excluded;
}

function withoutComments(string $contents): string
{
    $code = '';

    foreach (token_get_all($contents) as $token) {
        if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
            continue;
        }

        $code .= is_array($token) ? $token[1] : $token;
    }

    return $code;
}

function phpFilesShippedInImage(): array
{
    $files = [];
    $finder = Finder::create()->files()->name('*.php')->in(array_map(base_path(...), ['app', 'bootstrap', 'config', 'database', 'routes']));

    foreach ($finder as $file) {
        $relativePath = ltrim(str_replace(base_path(), '', $file->getRealPath()), '/');

        if (! excludedFromImageContext($relativePath)) {
            $files[$relativePath] = $file->getContents();
        }
    }

    return $files;
}

it('instala sem os pacotes de documentação, Sail e teste quando o composer roda sem dev, e com o servidor de WebSocket', function (): void {
    $composer = json_decode(file_get_contents(base_path('composer.json')), true);
    $lock = json_decode(file_get_contents(base_path('composer.lock')), true);

    $productionPackages = array_merge(array_keys($composer['require']), array_column($lock['packages'], 'name'));

    expect(array_values(array_intersect(DEV_ONLY_PACKAGES, $productionPackages)))->toBe([])
        ->and($composer['require'])->toHaveKey('laravel/reverb');
});

it('deixa fora do contexto da imagem as factories, os seeders de teste, o Scribe, os scripts da VPS e o docker/ que não é de produção', function (string $path): void {
    expect(file_exists(base_path($path)))->toBeTrue()
        ->and(excludedFromImageContext($path))->toBeTrue();
})->with([
    'database/factories/UserFactory.php',
    'database/seeders/DatabaseSeeder.php',
    'database/seeders/TestUsersSeeder.php',
    'database/seeders/DemoAgendaSeeder.php',
    'database/seeders/ProcedureProfessionalSeeder.php',
    'config/scribe.php',
    'app/Support/Scribe/NullObjectResponseFields.php',
    'docker/scheduler/luxclin.cron',
    'deploy/deploy.sh',
]);

it('mantém no contexto da imagem tudo o que a produção executa', function (): void {
    $required = array_map(fn (string $seeder): string => "database/seeders/{$seeder}.php", PRODUCTION_SEEDERS);
    $required = [...$required, 'docker/prod/entrypoint.sh', 'artisan', 'composer.json', 'composer.lock', 'public/index.php'];

    $required = [...$required, 'bootstrap/app.php', 'bootstrap/providers.php'];

    foreach (['database/migrations', 'database/schema', 'resources/views', 'lang', 'routes', 'config'] as $directory) {
        foreach (Finder::create()->files()->notName('*.md')->in(base_path($directory)) as $file) {
            $required[] = ltrim(str_replace(base_path(), '', $file->getRealPath()), '/');
        }
    }

    $required = array_diff($required, ['config/scribe.php']);
    $missing = array_values(array_filter($required, fn (string $path): bool => excludedFromImageContext($path)));

    expect($missing)->toBe([])
        ->and(count($required))->toBeGreaterThan(100);
});

it('não referencia em runtime classe de pacote que só existe na instalação de dev', function (): void {
    $offenders = [];

    foreach (phpFilesShippedInImage() as $path => $contents) {
        $attributeImport = '/^use Knuckles\\\\Scribe\\\\Attributes\\\\(\w+)(?: as (\w+))?;$/m';
        preg_match_all($attributeImport, $contents, $imports, PREG_SET_ORDER);
        $attributeNames = array_map(fn (array $import): string => $import[2] ?? $import[1], $imports);

        $patterns = ['/Knuckles\\\\|Laravel\\\\Sail|Faker\\\\|\bfake\(|->faker\b|->newInstance\(/'];

        if ($attributeNames !== []) {
            $patterns[] = '/\bnew\s+(?:'.implode('|', $attributeNames).')\b|\b(?:'.implode('|', $attributeNames).')::/';
        }

        foreach ($patterns as $pattern) {
            if (preg_match($pattern, preg_replace($attributeImport, '', withoutComments($contents)), $match) === 1) {
                $offenders[$path] = $match[0];
            }
        }
    }

    expect($offenders)->toBe([]);
});

it('não referencia factory nem classe de arquivo que ficou fora da imagem', function (): void {
    $excludedClasses = [];

    foreach (Finder::create()->files()->name('*.php')->in(array_map(base_path(...), ['app', 'config', 'database'])) as $file) {
        $relativePath = ltrim(str_replace(base_path(), '', $file->getRealPath()), '/');

        if (excludedFromImageContext($relativePath) && ctype_upper($file->getBasename()[0])) {
            $excludedClasses[] = $file->getBasename('.php');
        }
    }

    $pattern = '/::factory\(|\b(?:'.implode('|', array_map(preg_quote(...), $excludedClasses)).')\b/';
    $offenders = [];

    foreach (phpFilesShippedInImage() as $path => $contents) {
        if (preg_match($pattern, preg_replace('/^use [^;]+;$/m', '', withoutComments($contents)), $match) === 1) {
            $offenders[$path] = $match[0];
        }
    }

    expect($excludedClasses)->toContain('TestUsersSeeder', 'NullObjectResponseFields')
        ->and($offenders)->toBe([]);
});

it('mantém o S3 na lista enxuta do AWS SDK e nenhum código usa outro cliente AWS', function (): void {
    $composer = json_decode(file_get_contents(base_path('composer.json')), true);
    $keptServices = $composer['extra']['aws/aws-sdk-php'];

    $usedServices = [];

    foreach (phpFilesShippedInImage() as $contents) {
        preg_match_all('/\bAws\\\\(\w+)\\\\/', $contents, $matches);
        array_push($usedServices, ...$matches[1]);
    }

    expect($keptServices)->toContain('S3')
        ->and(array_values(array_diff(array_unique($usedServices), $keptServices)))->toBe([]);
});
