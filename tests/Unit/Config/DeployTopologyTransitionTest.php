<?php

declare(strict_types=1);

use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Symfony\Component\Yaml\Yaml;

const TOPOLOGY_FAKE_DOCKER = <<<'BASH'
#!/usr/bin/env bash
# Dublê do docker. Limites: não lê o compose nem cria container. A tag efetiva é a BACKEND_TAG do ambiente
# ou a do .env do diretório corrente; o up grava essa tag como a que está no ar, menos o que recria só o
# nginx. O nginx -t não lê o template: só reprova com FAKE_FAIL=nginx-t. O health responde 200 só se a tag
# no ar estiver em FAKE_HEALTHY_TAGS; o resto sempre passa.
effective=${BACKEND_TAG:-$(awk 'index($0, "BACKEND_TAG=") == 1 { v = substr($0, 13) } END { print v }' .env)}
printf '%s|effective=%s|compose_file=%s\n' "$*" "$effective" "${COMPOSE_FILE:-}" >> "$FAKE_DIR/calls.log"
case "$*" in
    'compose run '*' nginx nginx -t') [[ ${FAKE_FAIL:-} != nginx-t ]]; exit ;;
    'compose up '*' --force-recreate '*' nginx') ;;
    'compose up'*) printf '%s' "$effective" > "$FAKE_DIR/running" ;;
    'compose exec'*)
        case " $FAKE_HEALTHY_TAGS " in
            *" $(cat "$FAKE_DIR/running") "*) printf '200' ;;
            *) printf '503' ;;
        esac ;;
esac
exit 0
BASH;

beforeEach(function (): void {
    $this->sandbox = sys_get_temp_dir().'/deploy-topology-'.bin2hex(random_bytes(6));
    $this->vps = "{$this->sandbox}/vps";
    $this->fake = "{$this->sandbox}/fake";

    File::copyDirectory(base_path('deploy'), "{$this->vps}/deploy");
    File::copyDirectory(base_path('docker/nginx'), "{$this->vps}/docker/nginx");
    File::copy(base_path('docker-compose.prod.yml'), "{$this->vps}/docker-compose.prod.yml");
    File::put("{$this->vps}/.compose-topology.sha256", "carimbo-da-topologia-anterior\n");
    File::put("{$this->vps}/.nginx-config.sha256", "carimbo-do-nginx-anterior\n");
    File::put("{$this->vps}/.env", "APP_ENV=production\nBACKEND_TAG=old-sha\nSENTRY_RELEASE=old-sha\n");
    File::ensureDirectoryExists("{$this->fake}/bin");
    File::ensureDirectoryExists("{$this->fake}/home");
    File::put("{$this->fake}/bin/docker", TOPOLOGY_FAKE_DOCKER);
    File::put("{$this->fake}/running", 'old-sha');
    chmod("{$this->fake}/bin/docker", 0755);
});

afterEach(function (): void {
    File::deleteDirectory($this->sandbox);
});

function runTopologyDeploy(string $vps, string $fake, string $tag, string $healthyTags, string $failing = ''): ProcessResult
{
    File::delete("{$fake}/calls.log");

    return Process::env([
        'PATH' => "{$fake}/bin:".getenv('PATH'),
        'FAKE_DIR' => $fake,
        'FAKE_FAIL' => $failing,
        'FAKE_HEALTHY_TAGS' => $healthyTags,
        'HOME' => "{$fake}/home",
        'DEPLOY_HEALTH_TIMEOUT' => '11',
        'DEPLOY_HEALTH_INTERVAL' => '1',
    ])->timeout(90)->run(['bash', "{$vps}/deploy/deploy.sh", 'backend', $tag]);
}

function topologyCalls(string $fake): array
{
    return file_exists("{$fake}/calls.log") ? file("{$fake}/calls.log", FILE_IGNORE_NEW_LINES) : [];
}

function topologyNginxRecreations(string $fake): array
{
    return array_values(array_filter(
        array_map(fn (string $call): string => strstr($call, '|', true), topologyCalls($fake)),
        fn (string $command): bool => str_ends_with($command, ' nginx nginx -t') || preg_match('/^compose up .*--force-recreate.* nginx$/', $command) === 1,
    ));
}

function topologyCommands(string $fake): array
{
    return array_map(fn (string $call): string => strstr($call, '|', true), topologyCalls($fake));
}

function topologyStackUps(string $fake): array
{
    return array_values(array_map(
        fn (string $command): array => explode(' ', $command),
        array_filter(topologyCommands($fake), fn (string $command): bool => str_starts_with($command, 'compose up ')),
    ));
}

function topologyComposeFilesOf(string $fake, string $needle): array
{
    return array_values(array_map(
        fn (string $call): string => substr(strrchr($call, '|'), 1),
        array_filter(topologyCalls($fake), fn (string $call): bool => str_contains(strstr($call, '|', true), $needle)),
    ));
}

it('na publicação que muda o compose, roda migrate, catalog-sync e scrub-pii ligados às redes das duas topologias, e deixa a subida da pilha e a rematerialização no compose de produção', function (): void {
    $result = runTopologyDeploy($this->vps, $this->fake, 'new-sha', 'new-sha');

    $transitionNetworks = Yaml::parseFile(base_path('deploy/topology-transition.compose.yml'))['services']['app']['networks'] ?? [];
    $productionNetworks = array_keys(Yaml::parseFile(base_path('docker-compose.prod.yml'))['networks'] ?? []);

    expect($result->exitCode())->toBe(0)
        ->and([
            topologyComposeFilesOf($this->fake, ' app migrate'),
            topologyComposeFilesOf($this->fake, 'billing:catalog-sync'),
            topologyComposeFilesOf($this->fake, 'failed-jobs:scrub-pii'),
        ])->each->toBe(['compose_file=docker-compose.prod.yml:deploy/topology-transition.compose.yml'])
        ->and([
            topologyComposeFilesOf($this->fake, 'compose up -d --wait'),
            topologyComposeFilesOf($this->fake, 'ml:build-features'),
        ])->each->toBe(['compose_file=docker-compose.prod.yml'])
        ->and($transitionNetworks)->toEqualCanonicalizing(['backend', 'internal'])
        ->and(array_diff($transitionNetworks, $productionNetworks))->toBe([]);
});

it('quando a pilha inteira sobe pela topologia nova, confere o nginx só uma vez antes da subida, grava o carimbo do nginx junto e não recria o nginx nem nessa publicação nem na seguinte', function (): void {
    $topology = runTopologyDeploy($this->vps, $this->fake, 'new-sha', 'new-sha');
    $recreatedOnTopology = topologyNginxRecreations($this->fake);

    $next = runTopologyDeploy($this->vps, $this->fake, 'newer-sha', 'newer-sha');

    expect($topology->exitCode())->toBe(0)
        ->and($recreatedOnTopology)->toBe(['compose run --rm --no-deps -T nginx nginx -t'])
        ->and(File::get("{$this->vps}/.nginx-config.sha256"))->not->toBe("carimbo-do-nginx-anterior\n")
        ->and($next->exitCode())->toBe(0)
        ->and(topologyNginxRecreations($this->fake))->toBe([]);
});

it('na publicação que muda o compose, confere o nginx sem rede antes de subir a pilha inteira com --force-recreate', function (): void {
    $result = runTopologyDeploy($this->vps, $this->fake, 'new-sha', 'new-sha');
    $commands = topologyCommands($this->fake);
    $checkAt = array_search('compose run --rm --no-deps -T nginx nginx -t', $commands, true);
    $upAt = array_search(true, array_map(fn (string $command): bool => str_starts_with($command, 'compose up '), $commands), true);

    expect($result->exitCode())->toBe(0)
        ->and($checkAt)->toBeInt()
        ->and($upAt)->toBeInt()
        ->and($checkAt < $upAt)->toBeTrue()
        ->and(topologyComposeFilesOf($this->fake, 'nginx nginx -t'))->toBe(['compose_file=docker-compose.prod.yml:deploy/nginx-check.compose.yml'])
        ->and(topologyStackUps($this->fake))->toHaveCount(1)
        ->and(topologyStackUps($this->fake)[0])->toEqualCanonicalizing(['compose', 'up', '-d', '--wait', '--force-recreate']);
});

it('com o nginx -t reprovado na publicação que muda o compose, desiste sem migrar nem subir nada, sem trocar a tag nem os carimbos, e sai 9', function (): void {
    $result = runTopologyDeploy($this->vps, $this->fake, 'new-sha', 'new-sha', 'nginx-t');
    $appRuns = array_filter(topologyCommands($this->fake), fn (string $command): bool => str_starts_with($command, 'compose run ') && str_contains($command, ' app '));

    expect($result->exitCode())->toBe(9)
        ->and(topologyCommands($this->fake))->toContain('compose run --rm --no-deps -T nginx nginx -t')
        ->and($appRuns)->toBe([])
        ->and(topologyStackUps($this->fake))->toBe([])
        ->and(File::get("{$this->vps}/.env"))->toContain("BACKEND_TAG=old-sha\n")->not->toContain('new-sha')
        ->and(File::get("{$this->vps}/.compose-topology.sha256"))->toBe("carimbo-da-topologia-anterior\n")
        ->and(File::get("{$this->vps}/.nginx-config.sha256"))->toBe("carimbo-do-nginx-anterior\n");
});

it('com o nginx -t reprovado na publicação que muda o compose, devolve o .env à config publicada com modo 600 e sem sobra', function (): void {
    File::put("{$this->vps}/.env", "APP_ENV=production\nAPP_KEY=base64:publicada\nBACKEND_TAG=old-sha\nSENTRY_RELEASE=old-sha\n");
    Process::input("APP_ENV=production\nAPP_KEY=base64:nova\n")->run(['bash', "{$this->vps}/deploy/write-env.sh", '.env'])->throw();

    $result = runTopologyDeploy($this->vps, $this->fake, 'new-sha', 'new-sha', 'nginx-t');

    expect($result->exitCode())->toBe(9)
        ->and(File::get("{$this->vps}/.env"))->toContain("APP_KEY=base64:publicada\n")->not->toContain('base64:nova')
        ->and(fileperms("{$this->vps}/.env") & 0777)->toBe(0600)
        ->and(glob("{$this->vps}/.env.*"))->toBe([]);
});

it('quando a pilha subida pela topologia nova reprova no health, o rollback sobe a pilha inteira sem forçar a recriação', function (): void {
    $result = runTopologyDeploy($this->vps, $this->fake, 'new-sha', 'old-sha');
    $ups = topologyStackUps($this->fake);

    expect($result->exitCode())->toBe(6)
        ->and($ups)->toHaveCount(2)
        ->and($ups[0])->toEqualCanonicalizing(['compose', 'up', '-d', '--wait', '--force-recreate'])
        ->and($ups[1])->toEqualCanonicalizing(['compose', 'up', '-d', '--wait']);
});
