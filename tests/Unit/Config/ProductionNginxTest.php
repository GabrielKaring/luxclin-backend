<?php

declare(strict_types=1);

use Symfony\Component\Yaml\Yaml;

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

function nginxWithSnippets(string $body): string
{
    return preg_replace_callback(
        '/^\s*include\s+snippets\/([\w.-]+);/m',
        fn (array $match): string => file_get_contents(base_path("docker/nginx/snippets/{$match[1]}")),
        $body,
    );
}

function nginxWebhookLogsSnippet(): string
{
    return file_get_contents(base_path('docker/nginx/snippets/webhook-logs.conf'));
}

/**
 * @return list<string>
 */
function nginxDirectives(string $config, string $name): array
{
    preg_match_all('/^\s*'.preg_quote($name, '/').'\s+([^;]+);/m', $config, $matches);

    return array_map(fn (string $value): string => trim(preg_replace('/\s+/', ' ', $value)), $matches[1]);
}

function nginxLocationServing(string $serverBody, string $path): ?string
{
    $chosen = null;
    $chosenLength = -1;
    foreach (nginxBlocks($serverBody, 'location') as $location) {
        expect($location['header'])->not->toMatch('/^~/');

        [$modifier, $prefix] = str_contains($location['header'], ' ')
            ? explode(' ', $location['header'], 2)
            : ['', $location['header']];

        if ($modifier === '=' && $prefix === $path) {
            return $location['body'];
        }
        if ($modifier !== '=' && str_starts_with($path, $prefix) && strlen($prefix) > $chosenLength) {
            $chosen = $location['body'];
            $chosenLength = strlen($prefix);
        }
    }

    return $chosen;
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

it('no host público da API só encaminha POST em /api/webhooks/, o health filtrado pela URI crua e o WebSocket em /app/, e devolve 404 para o resto', function (): void {
    $locations = nginxApiPublicLocations();

    expect(array_keys($locations))->toEqualCanonicalizing(['^~ /api/webhooks/', '= /api/health', '^~ /app/', '/'])
        ->and($locations['/'])->toBe('return 404;')
        ->and($locations['^~ /api/webhooks/'])
        ->toBe('include snippets/webhook-logs.conf; if ($request_method != POST) { return 404; } include snippets/laravel-fastcgi.conf;')
        ->and($locations['= /api/health'])->toStartWith('if ($api_health_allowed = 0) { return 404; } ')
        ->toEndWith(' include snippets/laravel-fastcgi.conf;');
});

it('encaminha ao reverb só o caminho /app/ do host da API, como WebSocket e com timeout acima do ping do servidor', function (): void {
    $apiServers = array_values(array_filter(
        nginxBlocks(nginxTemplate(), 'server'),
        fn (array $server): bool => nginxDirective($server['body'], 'server_name') === '${API_DOMAIN}',
    ));
    $websocket = nginxLocationServing($apiServers[0]['body'], '/app/app-key');
    $upstream = nginxDirective($websocket, 'proxy_pass');
    preg_match('/^\s*set\s+'.preg_quote((string) $upstream, '/').'\s+([^;]+);/m', $websocket, $target);
    preg_match_all('/^\s*proxy_set_header\s+(\S+)\s+([^;]+);/m', $websocket, $headers);
    $pingInterval = config('reverb.apps.apps.0.ping_interval');

    expect($target[1] ?? null)->toBe('http://reverb:8080')
        ->and(nginxDirective($websocket, 'proxy_http_version'))->toBe('1.1')
        ->and(array_combine($headers[1], $headers[2]))->toMatchArray(['Upgrade' => '$http_upgrade', 'Connection' => '"upgrade"'])
        ->and(nginxDurationInSeconds((string) nginxDirective($websocket, 'proxy_read_timeout')))->toBeGreaterThan($pingInterval)
        ->and(trim((string) nginxLocationServing($apiServers[0]['body'], '/apps/luxclin/events')))->toBe('return 404;')
        ->and(trim((string) nginxLocationServing($apiServers[0]['body'], '/app')))->toBe('return 404;');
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

it('envia um único HSTS, com includeSubDomains, em cada server block com certificado e em nenhum outro', function (): void {
    $template = nginxTemplate();
    $servers = nginxBlocks($template, 'server');

    $outsideServers = $template;
    foreach (array_reverse($servers) as $server) {
        $outsideServers = substr_replace($outsideServers, '', $server['start'], $server['end'] - $server['start']);
    }

    $hstsByServer = array_map(
        fn (array $server): array => preg_match_all('/^\s*add_header\s+Strict-Transport-Security\s+(.+);\s*$/m', $server['body'], $matches)
            ? $matches[1]
            : [],
        $servers,
    );
    $withCertificate = array_keys(array_filter($servers, fn (array $server): bool => nginxDirective($server['body'], 'ssl_certificate') !== null));
    $withHsts = array_keys(array_filter($hstsByServer));

    expect($withCertificate)->toHaveCount(2)
        ->and($withHsts)->toBe($withCertificate)
        ->and($outsideServers)->not->toContain('Strict-Transport-Security');

    foreach ($withCertificate as $index) {
        expect($hstsByServer[$index])->toBe(['"max-age=31536000; includeSubDomains" always']);
    }
});

it('não deixa location de server block com certificado declarar add_header, que descartaria o HSTS herdado do server', function (): void {
    $locations = collect(nginxBlocks(nginxTemplate(), 'server'))
        ->filter(fn (array $server): bool => nginxDirective($server['body'], 'ssl_certificate') !== null)
        ->flatMap(fn (array $server): array => nginxBlocks($server['body'], 'location'));

    expect($locations)->not->toBeEmpty()
        ->each(fn ($location) => expect(nginxDirectives(nginxWithSnippets($location->value['body']), 'add_header'))->toBe([]));
});

it('envia do nginx para o web só o HSTS, sem os headers de segurança que ficam a cargo do Next', function (): void {
    $appServers = array_values(array_filter(
        nginxBlocks(nginxTemplate(), 'server'),
        fn (array $server): bool => nginxDirective($server['body'], 'server_name') === '${APP_DOMAIN}'
            && nginxDirective($server['body'], 'ssl_certificate') !== null,
    ));

    expect($appServers)->toHaveCount(1);

    preg_match_all('/^\s*add_header\s+(\S+)/m', nginxWithSnippets($appServers[0]['body']), $headers);

    expect($headers[1])->toBe(['Strict-Transport-Security']);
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

it('grava o log dos webhooks sem nenhuma variável que carregue a query da requisição', function (): void {
    preg_match('/^\\s*log_format\\s+webhook\\s+([^;]+);/m', nginxTemplate(), $format);

    expect($format[1] ?? null)->not->toBeNull()
        ->not->toMatch('/\$(request|request_uri|args|query_string|arg_\w+)\b/');
});

it('faz o snippet de log dos webhooks gravar o acesso só no formato sem query e o erro só em crit', function (): void {
    $snippet = nginxWebhookLogsSnippet();

    expect(nginxDirectives($snippet, 'access_log'))->not->toBeEmpty()->each->toEndWith(' webhook')
        ->and(nginxDirectives($snippet, 'error_log'))->not->toBeEmpty()->each->toEndWith(' crit');
});

it('aplica o log sem query ao webhook em toda porta pública do host da API e no servidor padrão da porta 80', function (): void {
    $servers = nginxBlocks(nginxTemplate(), 'server');

    $apiPublic = array_values(array_filter(
        $servers,
        fn (array $server): bool => str_contains((string) nginxDirective($server['body'], 'server_name'), '${API_DOMAIN}')
            && preg_match('/^(80|443)\b/', (string) nginxDirective($server['body'], 'listen')) === 1,
    ));
    $ports = array_map(fn (array $server): string => strtok(nginxDirective($server['body'], 'listen'), ' '), $apiPublic);

    expect($ports)->toEqualCanonicalizing(['80', '443']);

    foreach ($apiPublic as $server) {
        $location = nginxLocationServing($server['body'], '/api/webhooks/abacatepay');

        expect($location)->not->toBeNull()
            ->toContain('include snippets/webhook-logs.conf;')
            ->and(nginxDirectives($location, 'access_log'))->toBeEmpty();
    }

    $default80 = array_values(array_filter(
        $servers,
        fn (array $server): bool => nginxDirective($server['body'], 'listen') === '80 default_server',
    ));

    expect($default80)->toHaveCount(1)
        ->and(nginxDirectives($default80[0]['body'], 'access_log'))->not->toBeEmpty()->each->toEndWith(' webhook');
});

function nginxServersListeningOn(string $port): array
{
    return array_values(array_filter(
        nginxBlocks(nginxTemplate(), 'server'),
        fn (array $server): bool => preg_match('/^(\S+:)?'.$port.'(\s|$)/', (string) nginxDirective($server['body'], 'listen')) === 1,
    ));
}

it('no listener interno 8080 só entrega ao php a API versionada, a interna e o health, e devolve 404 ao resto', function (): void {
    $internal = nginxServersListeningOn('8080');

    expect($internal)->toHaveCount(1);

    $handling = [];
    foreach (['/api/v1/auth/login', '/api/internal/feature-store/clients/abc', '/api/health', '/up', '/oauth/token', '/api/webhooks/abacatepay', '/', '/api/healthx', '/api/v1x/auth/login'] as $path) {
        $location = trim((string) nginxLocationServing($internal[0]['body'], $path));
        $handling[$path] = match (true) {
            $location === 'return 404;' => '404',
            str_contains($location, 'include snippets/laravel-fastcgi.conf;') && ! str_contains($location, 'return') => 'php',
            default => $location,
        };
    }

    expect($handling)->toBe([
        '/api/v1/auth/login' => 'php',
        '/api/internal/feature-store/clients/abc' => 'php',
        '/api/health' => 'php',
        '/up' => '404',
        '/oauth/token' => '404',
        '/api/webhooks/abacatepay' => '404',
        '/' => '404',
        '/api/healthx' => '404',
        '/api/v1x/auth/login' => '404',
    ]);
});

it('repassa ao ML, num listener 8001 que só a rede backend alcança, a requisição de app e worker', function (): void {
    $compose = Yaml::parseFile(base_path('docker-compose.prod.yml'));
    $address = $compose['services']['nginx']['networks']['backend']['ipv4_address'] ?? null;
    $backendSubnet = $compose['networks']['backend']['ipam']['config'][0]['subnet'] ?? null;
    $servers = nginxServersListeningOn('8001');

    expect($address)->not->toBeNull()
        ->and($servers)->toHaveCount(1);

    $listen = nginxDirective($servers[0]['body'], 'listen');
    $boundToBackend = $listen === "{$address}:8001";
    $filteredToBackend = $listen === '8001'
        && nginxDirectives($servers[0]['body'], 'allow') === [$backendSubnet]
        && nginxDirectives($servers[0]['body'], 'deny') === ['all'];

    $location = nginxLocationServing($servers[0]['body'], '/predict');
    $upstream = nginxDirective((string) $location, 'proxy_pass');
    preg_match('/^\s*set\s+'.preg_quote((string) $upstream, '/').'\s+([^;]+);/m', (string) $location, $target);

    expect($boundToBackend || $filteredToBackend)->toBeTrue()
        ->and($target[1] ?? null)->toBe('http://ml:8001');
});
