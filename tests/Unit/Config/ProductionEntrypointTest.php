<?php

declare(strict_types=1);

use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\Process;
use Symfony\Component\Yaml\Yaml;

function productionEntrypoint(): string
{
    return file_get_contents(base_path('docker/prod/entrypoint.sh'));
}

/**
 * O php falso aceita qualquer comando artisan: a subida que chega ao exec cria o marcador.
 *
 * @param  array<string, string>  $env
 * @return array{0: ProcessResult, 1: bool}
 */
function runProductionEntrypoint(array $env): array
{
    $bin = sys_get_temp_dir().'/entrypoint-fake-php-'.bin2hex(random_bytes(6));
    $marker = "{$bin}/served";
    mkdir($bin);
    file_put_contents("{$bin}/php", "#!/bin/sh\nexit 0\n");
    chmod("{$bin}/php", 0755);

    $result = Process::env(['PATH' => $bin.':'.getenv('PATH'), ...$env])
        ->run(['sh', base_path('docker/prod/entrypoint.sh'), 'touch', $marker]);
    $served = file_exists($marker);

    array_map('unlink', glob("{$bin}/*"));
    rmdir($bin);

    return [$result, $served];
}

function sortedQueueWorkFlags(array $tokens): array
{
    $flags = array_values(array_filter($tokens, fn (string $token): bool => str_starts_with($token, '--')));
    sort($flags);

    return $flags;
}

it('dá ao worker da imagem de produção os mesmos flags de queue:work do worker do compose local', function (): void {
    preg_match('/queue:work\s+redis\s+(.*?)\n\s*;;/s', productionEntrypoint(), $match);

    $imageTokens = preg_split('/[\s\\\\]+/', trim($match[1] ?? ''), -1, PREG_SPLIT_NO_EMPTY);
    $composeTokens = Yaml::parseFile(base_path('docker-compose.yml'))['services']['worker']['command'];

    expect(sortedQueueWorkFlags($imageTokens))->toBe(sortedQueueWorkFlags($composeTokens))
        ->and(sortedQueueWorkFlags($imageTokens))->not->toBeEmpty();
});

it('aborta a subida do container quando a conferência de configuração falha, antes de servir qualquer papel', function (): void {
    $entrypoint = productionEntrypoint();

    $checkPosition = strpos($entrypoint, 'php artisan deploy:check-config');
    $firstExecPosition = strpos($entrypoint, 'exec ');

    expect($entrypoint)->toMatch('/^set -[a-z]*e[a-z]*\b/m')
        ->and($checkPosition)->not->toBeFalse()
        ->and($checkPosition)->toBeLessThan($firstExecPosition)
        ->and(strpos($entrypoint, 'php artisan config:cache'))->toBeLessThan($checkPosition);
});

it('recusa subir a imagem de produção com APP_ENV diferente de production, sem servir o papel pedido', function (string $appEnv): void {
    [$result, $served] = runProductionEntrypoint(['APP_ENV' => $appEnv]);

    expect($result->exitCode())->not->toBe(0)
        ->and($served)->toBeFalse();
})->with(['local', 'testing', 'staging']);

it('sobe a imagem de produção e serve o papel pedido com APP_ENV=production', function (): void {
    [$result, $served] = runProductionEntrypoint(['APP_ENV' => 'production']);

    expect($result->exitCode())->toBe(0)
        ->and($served)->toBeTrue();
});
