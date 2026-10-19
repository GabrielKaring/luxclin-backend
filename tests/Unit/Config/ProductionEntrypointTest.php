<?php

declare(strict_types=1);

use Symfony\Component\Yaml\Yaml;

function productionEntrypoint(): string
{
    return file_get_contents(base_path('docker/prod/entrypoint.sh'));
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
