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

function nginxApiPublicLocations(): array
{
    $apiServers = array_values(array_filter(
        nginxBlocks(nginxTemplate(), 'server'),
        fn (array $server): bool => nginxDirective($server['body'], 'server_name') === '${API_DOMAIN}',
    ));

    expect($apiServers)->toHaveCount(1);

    $locations = [];
    foreach (nginxBlocks($apiServers[0]['body'], 'location') as $location) {
        $locations[$location['header']] = preg_replace('/\s+/', ' ', trim($location['body']));
    }

    return $locations;
}

function nginxMapResult(string $variable, array $values): string
{
    $maps = array_values(array_filter(
        nginxBlocks(nginxTemplate(), 'map'),
        fn (array $map): bool => str_ends_with($map['header'], " {$variable}"),
    ));

    expect($maps)->toHaveCount(1);

    $source = trim(substr($maps[0]['header'], 0, -strlen(" {$variable}")), '"');
    $subject = strtr($source, $values);

    preg_match_all('/^\s*("(?:[^"\\\\]|\\\\.)*"|\S+)\s+(\S+);/m', $maps[0]['body'], $entries, PREG_SET_ORDER);

    $default = '';
    $exact = [];
    $regexes = [];
    foreach ($entries as [, $key, $value]) {
        $key = str_starts_with($key, '"') ? strtr(substr($key, 1, -1), ['\\"' => '"', '\\\\' => '\\']) : $key;
        match (true) {
            $key === 'default' => $default = $value,
            str_starts_with($key, '~*') => $regexes[] = ['#'.str_replace('#', '\\#', substr($key, 2)).'#i', $value],
            str_starts_with($key, '~') => $regexes[] = ['#'.str_replace('#', '\\#', substr($key, 1)).'#', $value],
            default => $exact[$key] = $value,
        };
    }

    if (isset($exact[$subject])) {
        return $exact[$subject];
    }
    foreach ($regexes as [$pattern, $value]) {
        if (preg_match($pattern, $subject) === 1) {
            return $value;
        }
    }

    return $default;
}

it('no host público da API só encaminha POST em /api/webhooks/ e o health filtrado pela URI crua, e devolve 404 para o resto', function (): void {
    $locations = nginxApiPublicLocations();

    expect(array_keys($locations))->toEqualCanonicalizing(['^~ /api/webhooks/', '= /api/health', '/'])
        ->and($locations['/'])->toBe('return 404;')
        ->and($locations['^~ /api/webhooks/'])
        ->toBe('if ($request_method != POST) { return 404; } include snippets/laravel-fastcgi.conf;')
        ->and($locations['= /api/health'])->toStartWith('if ($api_health_allowed = 0) { return 404; } ')
        ->toEndWith(' include snippets/laravel-fastcgi.conf;');
});

it('libera o health público só para GET e HEAD na URI exata como chegou: :dataset', function (string $method, string $requestUri, bool $allowed): void {
    $result = nginxMapResult('$api_health_allowed', ['$request_method' => $method, '$request_uri' => $requestUri]);

    expect($result)->toBe($allowed ? '1' : '0');
})->with([
    'GET' => ['GET', '/api/health', true],
    'HEAD' => ['HEAD', '/api/health', true],
    'GET com query' => ['GET', '/api/health?x=1', true],
    'HEAD com query' => ['HEAD', '/api/health?x', true],
    'barra no fim' => ['GET', '/api/health/', false],
    'ponto codificado no caminho' => ['GET', '/api/%2e/health', false],
    'ponto codificado no fim' => ['GET', '/api/health%2e', false],
    'barra dupla' => ['GET', '/api//health', false],
    'sufixo colado' => ['GET', '/api/healthx', false],
    'rota versionada' => ['GET', '/api/v1/health', false],
    'caixa trocada' => ['GET', '/API/health', false],
    'POST' => ['POST', '/api/health', false],
    'método em minúscula' => ['get', '/api/health', false],
]);

it('limita o health público por IP com 429 e deixa o listener interno sem limite', function (): void {
    $template = nginxTemplate();
    preg_match('/^\s*limit_req_zone\s+(\S+)\s+zone=api_health:\S+\s+rate=\S+;/m', $template, $zone);
    $internal = array_values(array_filter(
        nginxBlocks($template, 'server'),
        fn (array $server): bool => nginxDirective($server['body'], 'listen') === '8080',
    ));
    $health = nginxApiPublicLocations()['= /api/health'];

    expect($zone[1] ?? null)->toBe('$binary_remote_addr')
        ->and($health)->toMatch('/(^|[;}] )limit_req zone=api_health[ ;]/')
        ->and($health)->toContain('limit_req_status 429;')
        ->and($internal)->toHaveCount(1)
        ->and($internal[0]['body'])->not->toContain('limit_req');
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
