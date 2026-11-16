<?php

declare(strict_types=1);

use Dotenv\Dotenv;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\Yaml\Yaml;

function productionCompose(): array
{
    return Yaml::parseFile(base_path('docker-compose.prod.yml'));
}

function productionFpmPool(): array
{
    return parse_ini_file(base_path('docker/prod/php-fpm.conf'));
}

/**
 * @return list<string>
 */
function productionServiceNetworks(array $service): array
{
    $networks = $service['networks'] ?? [];
    $names = array_is_list($networks) ? $networks : array_keys($networks);
    sort($names);

    return $names;
}

function productionNginxBackendAddress(): ?string
{
    return productionCompose()['services']['nginx']['networks']['backend']['ipv4_address'] ?? null;
}

it('publica portas só no nginx, e só a 80 e a 443', function (): void {
    $services = productionCompose()['services'];

    $publishing = array_keys(array_filter($services, fn (array $service): bool => isset($service['ports'])));

    expect($publishing)->toBe(['nginx'])
        ->and($services['nginx']['ports'])->toEqualCanonicalizing(['80:80', '443:443']);
});

it('limita a memória de app, worker, reverb, pgsql e redis aos tetos do orçamento da VPS', function (): void {
    $services = productionCompose()['services'];

    $limits = array_map(
        fn (string $name): ?string => $services[$name]['deploy']['resources']['limits']['memory'] ?? null,
        ['app' => 'app', 'worker' => 'worker', 'reverb' => 'reverb', 'pgsql' => 'pgsql', 'redis' => 'redis'],
    );

    expect($limits)->toBe(['app' => '512M', 'worker' => '192M', 'reverb' => '128M', 'pgsql' => '512M', 'redis' => '128M']);
});

it('roda o reverb no papel reverb da imagem do app, na rede backend, escutando onde a aplicação publica', function (): void {
    $services = productionCompose()['services'];
    $env = Dotenv::parse(file_get_contents(base_path('.env.production.example')));

    preg_match('/reverb\)\s*\n\s*exec php artisan reverb:start --host=(\S+) --port=(\d+)\s*\n/', file_get_contents(base_path('docker/prod/entrypoint.sh')), $match);

    expect($services['reverb']['command'])->toBe('reverb')
        ->and($services['reverb']['image'])->toBe($services['app']['image'])
        ->and(productionServiceNetworks($services['reverb']))->toBe(['backend'])
        ->and($match[1] ?? null)->toBe('0.0.0.0')
        ->and([$env['REVERB_HOST'] ?? null, $env['REVERB_PORT'] ?? null, $env['REVERB_SCHEME'] ?? null])->toBe(['reverb', $match[2] ?? null, 'http']);
});

it('sobe o redis da fila com AOF, teto de 96mb sem descarte de chave e senha obrigatória', function (): void {
    $command = productionCompose()['services']['redis']['command'];

    $flags = [];
    foreach ($command as $index => $token) {
        if (str_starts_with($token, '--')) {
            $flags[$token] = $command[$index + 1] ?? null;
        }
    }

    expect($flags)->toMatchArray([
        '--appendonly' => 'yes',
        '--maxmemory' => '96mb',
        '--maxmemory-policy' => 'noeviction',
    ])
        ->and($flags['--requirepass'] ?? '')->toStartWith('${REDIS_QUEUE_PASSWORD:?');
});

it('roda o worker no papel worker da imagem, com prazo de parada maior que o timeout do job', function (): void {
    $worker = productionCompose()['services']['worker'];

    preg_match('/worker\)\s*\n\s*exec php artisan queue:work.*?--timeout=(\d+)/s', file_get_contents(base_path('docker/prod/entrypoint.sh')), $match);

    expect($worker['command'])->toBe('worker')
        ->and($match[1] ?? null)->not->toBeNull()
        ->and((int) rtrim((string) $worker['stop_grace_period'], 's'))->toBeGreaterThan((int) $match[1]);
});

it('declara o pm.max_children do pool do php-fpm em vez de herdar o default da imagem', function (): void {
    expect(productionFpmPool())->toHaveKey('pm.max_children')
        ->and(filter_var(productionFpmPool()['pm.max_children'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]))->not->toBeFalse();
});

it('dá ao pgsql mais memória compartilhada que os 64m default do Docker', function (): void {
    $shmSize = (string) (productionCompose()['services']['pgsql']['shm_size'] ?? '0');
    $units = ['k' => 1024, 'm' => 1024 ** 2, 'g' => 1024 ** 3];
    $suffix = strtolower(substr($shmSize, -1));
    $bytes = isset($units[$suffix]) ? (int) $shmSize * $units[$suffix] : (int) $shmSize;

    expect($bytes)->toBeGreaterThan(64 * 1024 ** 2);
});

function hostCronJobs(string $cronFile): array
{
    return array_values(array_filter(
        file(base_path($cronFile), FILE_IGNORE_NEW_LINES),
        fn (string $line): bool => trim($line) !== '' && ! str_starts_with(ltrim($line), '#'),
    ));
}

it('aponta todo job do cron do host para o compose de produção, direto ou por um script de deploy/ que roda contra ele', function (string $cronFile): void {
    $offTarget = array_filter(hostCronJobs($cronFile), function (string $job): bool {
        $composeCalls = substr_count($job, 'docker compose');
        if ($composeCalls > 0) {
            return substr_count($job, 'docker compose -f docker-compose.prod.yml ') !== $composeCalls;
        }

        return ! preg_match('#<DIR_DO_DEPLOY>/deploy/([a-z-]+\.sh)\b#', $job, $script)
            || ! is_file(base_path("deploy/{$script[1]}"))
            || ! preg_match('/^\s*use_stack$/m', file_get_contents(base_path("deploy/{$script[1]}")));
    });

    expect(hostCronJobs($cronFile))->not->toBeEmpty()
        ->and($offTarget)->toBe([]);
})->with(['docker/certbot/renew.cron', 'docker/scheduler/luxclin.cron', 'deploy/maintenance.cron', 'deploy/backup.cron']);

it('não descarta a saída dos jobs do cron de renovação, de manutenção e de backup: :dataset', function (string $cronFile): void {
    expect(hostCronJobs($cronFile))->not->toBeEmpty()
        ->each->not->toContain('/dev/null');
})->with(['docker/certbot/renew.cron', 'deploy/maintenance.cron', 'deploy/backup.cron']);

it('monta cada template do nginx por arquivo, para que um template apagado do repositório não seja carregado na VPS', function (): void {
    $volumes = productionCompose()['services']['nginx']['volumes'];
    $templates = array_map('basename', glob(base_path('docker/nginx/templates/*')));

    expect($templates)->not->toBeEmpty()
        ->and(array_filter($volumes, fn (string $volume): bool => str_starts_with($volume, './docker/nginx/templates:')))->toBe([]);
    foreach ($templates as $template) {
        expect($volumes)->toContain("./docker/nginx/templates/{$template}:/etc/nginx/templates/{$template}:ro");
    }
});

it('deixa na rede internal só a borda (nginx, web e ml) e põe nginx, app, worker, reverb, pgsql e redis na rede backend', function (): void {
    $services = productionCompose()['services'];

    $membership = array_map(fn (array $service): array => productionServiceNetworks($service), array_diff_key($services, ['certbot' => true]));

    expect($membership)->toEqualCanonicalizing([
        'nginx' => ['backend', 'internal'],
        'app' => ['backend'],
        'worker' => ['backend'],
        'reverb' => ['backend'],
        'pgsql' => ['backend'],
        'redis' => ['backend'],
        'web' => ['internal'],
        'ml' => ['internal'],
    ]);
});

it('mantém a sub-rede da internal, da qual sai o TRUSTED_PROXIES, e abre a backend em 10.74.0.0/24', function (): void {
    $networks = productionCompose()['networks'];

    expect($networks['internal']['ipam']['config'][0]['subnet'] ?? null)->toBe('10.73.0.0/24')
        ->and($networks['backend']['ipam']['config'][0]['subnet'] ?? null)->toBe('10.74.0.0/24');
});

it('fixa o endereço do nginx na rede backend dentro da sub-rede e fora da faixa que o Docker distribui, para que outro container nunca o receba', function (): void {
    $backend = productionCompose()['networks']['backend']['ipam']['config'][0] ?? [];
    $address = productionNginxBackendAddress();

    expect($address)->not->toBeNull()
        ->and($backend)->toHaveKey('subnet')
        ->and(IpUtils::checkIp($address, $backend['subnet']))->toBeTrue()
        ->and($backend)->toHaveKey('ip_range')
        ->and(IpUtils::checkIp($address, $backend['ip_range']))->toBeFalse()
        ->and($address)->not->toBe($backend['gateway'] ?? null);
});

it('aceita conexão FastCGI no php-fpm só do endereço fixo do nginx, sem deixar de repassar as variáveis do container', function (): void {
    $pool = parse_ini_file(base_path('docker/prod/php-fpm.conf'), false, INI_SCANNER_RAW);

    expect(productionNginxBackendAddress())->not->toBeNull()
        ->and($pool['listen.allowed_clients'] ?? null)->toBe(productionNginxBackendAddress())
        ->and($pool['clear_env'] ?? null)->toBe('no');
});

it('faz app e worker chamarem o ML pelo nginx da rede backend, sobrescrevendo o ML_SERVICE_URL do .env: :dataset', function (string $service): void {
    expect(productionCompose()['services'][$service]['environment']['ML_SERVICE_URL'] ?? null)->toBe('http://nginx:8001');
})->with(['app', 'worker']);
