<?php

declare(strict_types=1);

function nginxTemplate(): string
{
    return file_get_contents(base_path('docker/nginx/templates/default.conf.template'));
}

function nginxFastcgiSnippet(): string
{
    return file_get_contents(base_path('docker/nginx/snippets/laravel-fastcgi.conf'));
}

/**
 * @return list<array{header: string, body: string, start: int, end: int}>
 */
function nginxBlocks(string $config, string $directive): array
{
    preg_match_all('/(?<![\w$])'.$directive.'\b([^{;]*)\{/', $config, $matches, PREG_OFFSET_CAPTURE);

    $blocks = [];
    foreach ($matches[0] as $index => [$opening, $offset]) {
        $bodyStart = $offset + strlen($opening);
        $depth = 1;
        $cursor = $bodyStart;

        while ($depth > 0 && $cursor < strlen($config)) {
            $depth += match ($config[$cursor]) {
                '{' => 1,
                '}' => -1,
                default => 0,
            };
            $cursor++;
        }

        $blocks[] = [
            'header' => trim($matches[1][$index][0]),
            'body' => substr($config, $bodyStart, $cursor - 1 - $bodyStart),
            'start' => $offset,
            'end' => $cursor,
        ];
    }

    return $blocks;
}

function nginxDirective(string $config, string $name): ?string
{
    return preg_match('/^\s*'.preg_quote($name, '/').'\s+([^;]+);/m', $config, $match) ? trim($match[1]) : null;
}

function nginxSizeInBytes(string $size): int
{
    $units = ['K' => 1024, 'M' => 1024 ** 2, 'G' => 1024 ** 3];
    $suffix = strtoupper(substr($size, -1));

    return isset($units[$suffix]) ? (int) $size * $units[$suffix] : (int) $size;
}

function nginxDurationInSeconds(string $duration): int
{
    $units = ['s' => 1, 'm' => 60];
    $suffix = substr($duration, -1);

    return isset($units[$suffix]) ? (int) $duration * $units[$suffix] : (int) $duration;
}

it('no host público da API só encaminha POST em /api/webhooks/ e devolve 404 para o resto', function (): void {
    $apiServers = array_values(array_filter(
        nginxBlocks(nginxTemplate(), 'server'),
        fn (array $server): bool => nginxDirective($server['body'], 'server_name') === '${API_DOMAIN}',
    ));

    expect($apiServers)->toHaveCount(1);

    $locations = [];
    foreach (nginxBlocks($apiServers[0]['body'], 'location') as $location) {
        $locations[$location['header']] = preg_replace('/\s+/', ' ', trim($location['body']));
    }

    expect(array_keys($locations))->toEqualCanonicalizing(['^~ /api/webhooks/', '/'])
        ->and($locations['/'])->toBe('return 404;')
        ->and($locations['^~ /api/webhooks/'])
        ->toBe('if ($request_method != POST) { return 404; } include snippets/laravel-fastcgi.conf;');
});

it('aceita no nginx o mesmo tamanho de corpo que o php aceita em upload', function (string $directive): void {
    $ini = parse_ini_file(base_path('docker/prod/php.ini'));
    $nginxLimit = nginxDirective(nginxTemplate(), 'client_max_body_size');

    expect($nginxLimit)->not->toBeNull()
        ->and(nginxSizeInBytes($nginxLimit))->toBe(nginxSizeInBytes($ini[$directive]));
})->with(['upload_max_filesize', 'post_max_size']);

it('espera o php-fpm por mais tempo que o corte do request_terminate_timeout, contando o intervalo de checagem', function (): void {
    $nginxTimeout = nginxDirective(nginxFastcgiSnippet(), 'fastcgi_read_timeout');
    $fpmTimeout = parse_ini_file(base_path('docker/prod/php-fpm.conf'))['request_terminate_timeout'] ?? null;

    expect($nginxTimeout)->not->toBeNull()
        ->and($fpmTimeout)->not->toBeNull()
        ->and(nginxDurationInSeconds($nginxTimeout))->toBeGreaterThan(nginxDurationInSeconds($fpmTimeout) * 4 / 3);
});

it('não anuncia a versão do nginx', function (): void {
    expect(nginxDirective(nginxTemplate(), 'server_tokens'))->toBe('off');
});

it('envia HSTS exatamente nos server blocks que têm certificado', function (): void {
    $template = nginxTemplate();
    $servers = nginxBlocks($template, 'server');

    $outsideServers = $template;
    foreach (array_reverse($servers) as $server) {
        $outsideServers = substr_replace($outsideServers, '', $server['start'], $server['end'] - $server['start']);
    }

    $withHsts = array_keys(array_filter($servers, fn (array $server): bool => str_contains($server['body'], 'Strict-Transport-Security')));
    $withCertificate = array_keys(array_filter($servers, fn (array $server): bool => nginxDirective($server['body'], 'ssl_certificate') !== null));

    expect($withCertificate)->not->toBeEmpty()
        ->and($withHsts)->toBe($withCertificate)
        ->and($outsideServers)->not->toContain('Strict-Transport-Security');
});

it('resolve os upstreams por variável a cada requisição, com resolver declarado fora dos server blocks', function (): void {
    $template = nginxTemplate();
    $config = $template."\n".nginxFastcgiSnippet();

    preg_match_all('/^\s*(?:fastcgi_pass|proxy_pass)\s+([^;]+);/m', $config, $targets);

    $outsideServers = $template;
    foreach (array_reverse(nginxBlocks($template, 'server')) as $server) {
        $outsideServers = substr_replace($outsideServers, '', $server['start'], $server['end'] - $server['start']);
    }

    expect($targets[1])->not->toBeEmpty()
        ->each->toMatch('/^\$\w+$/')
        ->and(nginxDirective($outsideServers, 'resolver'))->toStartWith('127.0.0.11');
});

it('sobrescreve o X-Forwarded-Host com o host da requisição no proxy para o Next', function (): void {
    $appServers = array_values(array_filter(
        nginxBlocks(nginxTemplate(), 'server'),
        fn (array $server): bool => nginxDirective($server['body'], 'server_name') === '${APP_DOMAIN}'
            && str_contains($server['body'], 'ssl_certificate'),
    ));

    expect($appServers)->toHaveCount(1);

    preg_match_all('/^\s*proxy_set_header\s+(\S+)\s+([^;]+);/m', $appServers[0]['body'], $headers);

    expect(array_combine($headers[1], $headers[2]))->toHaveKey('X-Forwarded-Host', '$host');
});
