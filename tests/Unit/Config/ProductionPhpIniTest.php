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
