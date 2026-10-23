<?php

declare(strict_types=1);

function iniSizeInBytes(string $size): int
{
    $units = ['K' => 1024, 'M' => 1024 ** 2, 'G' => 1024 ** 3];
    $suffix = strtoupper(substr($size, -1));

    return isset($units[$suffix]) ? (int) $size * $units[$suffix] : (int) $size;
}

it('aceita na imagem de produção requisições de upload de pelo menos 64M', function (string $directive): void {
    $ini = parse_ini_file(base_path('docker/prod/php.ini'));

    expect($ini)->toHaveKey($directive)
        ->and(iniSizeInBytes($ini[$directive]))->toBeGreaterThanOrEqual(64 * 1024 ** 2);
})->with(['upload_max_filesize', 'post_max_size']);

it('desliga na imagem de produção o progresso de upload por sessão', function (): void {
    $ini = parse_ini_file(base_path('docker/prod/php.ini'), false, INI_SCANNER_TYPED);

    expect($ini)->toHaveKey('session.upload_progress.enabled')
        ->and($ini['session.upload_progress.enabled'])->toBeFalse();
});
