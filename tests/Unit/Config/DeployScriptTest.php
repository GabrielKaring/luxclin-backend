<?php

declare(strict_types=1);

use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;

const DEPLOY_SERVER_ENV = "APP_ENV=production\nBACKEND_TAG=old-sha\nFRONTEND_TAG=web-old\nML_TAG=ml-old\nSENTRY_RELEASE=old-sha\nAPP_KEY=base64:server\n";

const DEPLOY_SERVER_WEB_ENV = "PORT=3000\nAPI_URL=http://nginx:8080\n";

const FAKE_DOCKER = <<<'BASH'
#!/usr/bin/env bash
# Dublê do docker. Limites: não lê o compose nem cria container. A tag efetiva de um comando é a variável
# de ambiente da chave do serviço, ou a do .env do diretório corrente (a interpolação do Compose). O "up"
# grava essa tag como a que está no ar e copia FAKE_CONFIG_FILE como a config que o container leu (o
# env_file só é lido ao recriar). O health responde 200 só se a tag no ar estiver em FAKE_HEALTHY_TAGS e a
# config no ar não contiver a linha FAKE_BROKEN_CONFIG. O login grava a credencial no DOCKER_CONFIG em
# vigor (o padrão é ~/.docker), o logout a apaga, e o pull só passa com credencial no DOCKER_CONFIG dele.
# Com FAKE_HOLD_PULL, o pull grava o pid de quem o chamou e só termina quando o arquivo release aparece.
env_tag() { awk -v key="$FAKE_TAG_KEY" 'index($0, key "=") == 1 { v = substr($0, length(key) + 2) } END { print v }' .env; }
effective=${!FAKE_TAG_KEY:-$(env_tag)}
credentials=${DOCKER_CONFIG:-$HOME/.docker}/config.json
printf '%s|effective=%s|env_file=%s|docker_config=%s|compose_file=%s\n' "$*" "$effective" "$(env_tag)" "${DOCKER_CONFIG:-padrão}" "${COMPOSE_FILE:-}" >> "$FAKE_DIR/calls.log"
case "$*" in
    login*)
        cat > "$FAKE_DIR/login-stdin"
        [[ ${FAKE_FAIL:-} == login ]] && exit 1
        mkdir -p "$(dirname "$credentials")"
        printf 'ghcr.io=%s' "$4" > "$credentials"
        exit 0 ;;
    logout*) rm -f "$credentials"; exit 0 ;;
    'compose pull'*)
        if [[ -n ${FAKE_HOLD_PULL:-} ]]; then
            printf '%s' "$PPID" > "$FAKE_DIR/deploy.pid"
            for _ in $(seq 200); do [[ -e $FAKE_DIR/release ]] && break; sleep 0.1; done
        fi
        [[ ${FAKE_FAIL:-} == pull || ! -s $credentials ]] && exit 1; exit 0 ;;
    'compose run'*) [[ ${FAKE_FAIL:-} == migrate ]] && exit 1; exit 0 ;;
    'compose up'*) printf '%s' "$effective" > "$FAKE_DIR/running"; cp "$FAKE_CONFIG_FILE" "$FAKE_DIR/running-config"; exit 0 ;;
    'compose exec'*)
        if [[ -n ${FAKE_BROKEN_CONFIG:-} ]] && grep -qxF "$FAKE_BROKEN_CONFIG" "$FAKE_DIR/running-config"; then
            printf '503'
            exit 0
        fi
        case " $FAKE_HEALTHY_TAGS " in
            *" $(cat "$FAKE_DIR/running") "*) printf '200' ;;
            *) printf '503' ;;
        esac
        exit 0 ;;
esac
exit 99
BASH;

beforeEach(function (): void {
    $this->sandbox = sys_get_temp_dir().'/deploy-'.bin2hex(random_bytes(6));
    $this->vps = "{$this->sandbox}/vps";
    $this->fake = "{$this->sandbox}/fake";

    File::copyDirectory(base_path('deploy'), "{$this->vps}/deploy");
    File::put("{$this->vps}/.env", DEPLOY_SERVER_ENV);
    chmod("{$this->vps}/.env", 0600);
    File::put("{$this->vps}/web.env", DEPLOY_SERVER_WEB_ENV);
    chmod("{$this->vps}/web.env", 0600);
    File::ensureDirectoryExists("{$this->fake}/bin");
    File::ensureDirectoryExists("{$this->fake}/tmp");
    File::ensureDirectoryExists("{$this->fake}/home/.docker");
    File::put("{$this->fake}/home/.docker/config.json", 'ghcr.io=permanente');
    File::put("{$this->fake}/bin/docker", FAKE_DOCKER);
    chmod("{$this->fake}/bin/docker", 0755);
});

afterEach(function (): void {
    File::deleteDirectory($this->sandbox);
});

function runDeploy(string $vps, string $fake, array $args, array $scenario = [], string $stdin = ''): ProcessResult
{
    return deployProcess($vps, $fake, $args, $scenario, $stdin)->run();
}

function deployProcess(string $vps, string $fake, array $args, array $scenario = [], string $stdin = ''): PendingProcess
{
    $tagKey = ['backend' => 'BACKEND_TAG', 'web' => 'FRONTEND_TAG', 'ml' => 'ML_TAG'][$args[0] ?? ''] ?? 'BACKEND_TAG';
    File::put("{$fake}/running", ['BACKEND_TAG' => 'old-sha', 'FRONTEND_TAG' => 'web-old', 'ML_TAG' => 'ml-old'][$tagKey]);

    return Process::env([
        'PATH' => "{$fake}/bin:".getenv('PATH'),
        'FAKE_DIR' => $fake,
        'HOME' => "{$fake}/home",
        'TMPDIR' => "{$fake}/tmp",
        'FAKE_TAG_KEY' => $tagKey,
        'FAKE_CONFIG_FILE' => ['backend' => '.env', 'web' => 'web.env', 'ml' => 'ml.env'][$args[0] ?? ''] ?? '.env',
        'FAKE_HEALTHY_TAGS' => 'new-sha web-new old-sha web-old',
        'DEPLOY_HEALTH_TIMEOUT' => '11',
        'DEPLOY_HEALTH_INTERVAL' => '1',
        ...$scenario,
    ])->input($stdin)->timeout(60)->command(['bash', "{$vps}/deploy/deploy.sh", ...$args]);
}

function fakeDockerCalls(string $fake): array
{
    return file_exists("{$fake}/calls.log") ? file("{$fake}/calls.log", FILE_IGNORE_NEW_LINES) : [];
}

function runWriteEnv(string $vps, string $file, string $stdin): ProcessResult
{
    return Process::input($stdin)->run(['bash', "{$vps}/deploy/write-env.sh", $file]);
}

function deployEnvValue(string $vps, string $key, string $file = '.env'): ?string
{
    preg_match_all('/^'.preg_quote($key, '/').'=(.*)$/m', File::get("{$vps}/{$file}"), $matches);

    return $matches[1] === [] ? null : end($matches[1]);
}

describe('write-env.sh', function (): void {
    it('troca o .env pelo secret mantendo as tags e o release gravados pelo servidor, sem CR, com modo 600 no .env e no .prev mesmo vindo de 644, e sem temporário', function (): void {
        chmod("{$this->vps}/.env", 0644);
        $secret = "APP_ENV=production\r\nAPP_KEY=base64:secret\r\nBACKEND_TAG=do-secret\r\nSENTRY_LARAVEL_DSN=https://dsn\r\n";

        $result = runWriteEnv($this->vps, '.env', $secret);
        $env = File::get("{$this->vps}/.env");

        expect($result->exitCode())->toBe(0)
            ->and($env)->not->toContain("\r")
            ->and(deployEnvValue($this->vps, 'APP_KEY'))->toBe('base64:secret')
            ->and(deployEnvValue($this->vps, 'SENTRY_LARAVEL_DSN'))->toBe('https://dsn')
            ->and(deployEnvValue($this->vps, 'BACKEND_TAG'))->toBe('old-sha')
            ->and(deployEnvValue($this->vps, 'FRONTEND_TAG'))->toBe('web-old')
            ->and(deployEnvValue($this->vps, 'ML_TAG'))->toBe('ml-old')
            ->and(deployEnvValue($this->vps, 'SENTRY_RELEASE'))->toBe('old-sha')
            ->and(fileperms("{$this->vps}/.env") & 0777)->toBe(0600)
            ->and(glob("{$this->vps}/.env.*"))->toBe(["{$this->vps}/.env.prev"])
            ->and(File::get("{$this->vps}/.env.prev"))->toBe(DEPLOY_SERVER_ENV)
            ->and(fileperms("{$this->vps}/.env.prev") & 0777)->toBe(0600);
    });

    it('mantém no .prev a config publicada quando roda duas vezes sem publicação no meio', function (): void {
        runWriteEnv($this->vps, '.env', "APP_KEY=base64:primeiro\n");
        $result = runWriteEnv($this->vps, '.env', "APP_KEY=base64:segundo\n");

        expect($result->exitCode())->toBe(0)
            ->and(deployEnvValue($this->vps, 'APP_KEY'))->toBe('base64:segundo')
            ->and(File::get("{$this->vps}/.env.prev"))->toBe(DEPLOY_SERVER_ENV);
    });

    it('recusa com exit 2 sem tocar em arquivo nenhum: :dataset', function (string $file, string $stdin): void {
        $result = runWriteEnv($this->vps, $file, $stdin);

        expect($result->exitCode())->toBe(2)
            ->and(File::get("{$this->vps}/.env"))->toBe(DEPLOY_SERVER_ENV)
            ->and(glob("{$this->vps}/.env.*"))->toBe([])
            ->and(file_exists("{$this->vps}/{$file}"))->toBe($file === '.env')
            ->and(File::directories($this->sandbox))->toEqualCanonicalizing(["{$this->vps}", "{$this->fake}"])
            ->and(File::files($this->sandbox))->toBe([]);
    })->with([
        'entrada vazia' => ['.env', ''],
        'entrada só com espaços e CRLF' => ['.env', "  \r\n\t\n"],
        'caminho que sai do diretório' => ['../fora.env', "A=1\n"],
        'arquivo fora da lista' => ['docker-compose.prod.yml', "A=1\n"],
    ]);
});

describe('deploy.sh', function (): void {
    it('recusa a chamada com exit 2 antes de falar com o docker: :dataset', function (array $args, string $stdin): void {
        $result = runDeploy($this->vps, $this->fake, $args, stdin: $stdin);

        expect($result->exitCode())->toBe(2)
            ->and(fakeDockerCalls($this->fake))->toBe([])
            ->and(File::get("{$this->vps}/.env"))->toBe(DEPLOY_SERVER_ENV);
    })->with([
        'serviço desconhecido' => [['nginx', 'new-sha'], ''],
        'sem tag' => [['backend'], ''],
        'tag com ponto e vírgula' => [['backend', 'x;rm -rf /'], ''],
        'tag que sobe diretório' => [['backend', '../../x'], ''],
        '--registry-user sem usuário' => [['backend', 'new-sha', '--registry-user'], 'token'],
        '--registry-user sem token na entrada' => [['backend', 'new-sha', '--registry-user', 'bot'], ''],
    ]);

    it('publica o backend: login de uso único, pull e migrate na tag nova com o .env ainda na anterior, depois grava tag e release e recria app, worker e reverb sem dependências', function (): void {
        $result = runDeploy($this->vps, $this->fake, ['backend', 'new-sha', '--registry-user', 'bot'], stdin: 'ghcr-token');
        $calls = fakeDockerCalls($this->fake);
        $commands = array_map(fn (string $call): string => strstr($call, '|', true), $calls);

        expect($result->exitCode())->toBe(0)
            ->and($commands)->toBe([
                'login ghcr.io --username bot --password-stdin',
                'compose pull app worker reverb',
                'logout ghcr.io',
                'compose run --rm --no-deps -T app migrate',
                'compose up -d --no-deps app worker reverb',
                'compose exec -T nginx curl -sS -o /dev/null -w %{http_code} --max-time 5 http://127.0.0.1:8080/api/health',
            ])
            ->and(File::get("{$this->fake}/login-stdin"))->toBe('ghcr-token')
            ->and($calls[1])->toContain('|effective=new-sha|env_file=old-sha|')
            ->and($calls[3])->toContain('|effective=new-sha|env_file=old-sha|')
            ->and($calls[4])->toContain('|effective=new-sha|env_file=new-sha|')
            ->and(array_filter($calls, fn (string $call): bool => ! str_starts_with($call, 'log')))
            ->each->toEndWith('|compose_file=docker-compose.prod.yml')
            ->and(deployEnvValue($this->vps, 'BACKEND_TAG'))->toBe('new-sha')
            ->and(deployEnvValue($this->vps, 'SENTRY_RELEASE'))->toBe('new-sha')
            ->and(deployEnvValue($this->vps, 'APP_KEY'))->toBe('base64:server')
            ->and(fileperms("{$this->vps}/.env") & 0777)->toBe(0600);
    });

    it('faz login e pull do --registry-user num DOCKER_CONFIG descartável, apagado no fim, sem tocar na credencial permanente: :dataset', function (array $scenario, int $exitCode): void {
        $result = runDeploy($this->vps, $this->fake, ['backend', 'new-sha', '--registry-user', 'bot'], $scenario, 'ghcr-token');
        $registryCalls = array_values(array_filter(fakeDockerCalls($this->fake), fn (string $call): bool => preg_match('/^(login|logout|compose pull)/', $call) === 1));
        preg_match_all('/\|docker_config=([^|]*)\|/', implode("\n", $registryCalls), $configs);

        expect($result->exitCode())->toBe($exitCode)
            ->and($registryCalls)->not->toBeEmpty()
            ->and(array_unique($configs[1]))->toHaveCount(1)
            ->and($configs[1][0])->toStartWith("{$this->fake}/tmp/")
            ->and(File::get("{$this->fake}/home/.docker/config.json"))->toBe('ghcr.io=permanente')
            ->and(File::directories("{$this->fake}/tmp"))->toBe([]);
    })->with([
        'publica' => [[], 0],
        'login recusado' => [['FAKE_FAIL' => 'login'], 4],
        'pull recusado' => [['FAKE_FAIL' => 'pull'], 4],
    ]);

    it('apaga a credencial de uso único quando o deploy é encerrado por SIGTERM no meio do pull', function (): void {
        $running = deployProcess($this->vps, $this->fake, [], ['FAKE_HOLD_PULL' => '1'], 'ghcr-token')
            ->command(['bash', '-c', '"$@"; exit $?', 'deploy', 'bash', "{$this->vps}/deploy/deploy.sh", 'backend', 'new-sha', '--registry-user', 'bot'])
            ->start();
        for ($tries = 0; ! file_exists("{$this->fake}/deploy.pid") && $tries < 100; $tries++) {
            usleep(100_000);
        }

        posix_kill((int) File::get("{$this->fake}/deploy.pid"), SIGTERM);
        File::put("{$this->fake}/release", '');
        $result = $running->wait();

        expect($result->exitCode())->not->toBe(0)
            ->and(File::directories("{$this->fake}/tmp"))->toBe([])
            ->and(File::get("{$this->fake}/home/.docker/config.json"))->toBe('ghcr.io=permanente');
    });

    it('sem --registry-user, puxa com a credencial permanente e não faz login nem logout', function (): void {
        $result = runDeploy($this->vps, $this->fake, ['backend', 'new-sha']);
        $calls = fakeDockerCalls($this->fake);

        expect($result->exitCode())->toBe(0)
            ->and(array_filter($calls, fn (string $call): bool => str_starts_with($call, 'log')))->toBe([])
            ->and($calls[0])->toStartWith('compose pull app worker reverb|')->toContain('|docker_config=padrão|')
            ->and(File::get("{$this->fake}/home/.docker/config.json"))->toBe('ghcr.io=permanente');
    });

    it('publica o web recriando só o web e sem migrate, com o backend intocado no .env', function (): void {
        $result = runDeploy($this->vps, $this->fake, ['web', 'web-new']);
        $commands = array_map(fn (string $call): string => strstr($call, '|', true), fakeDockerCalls($this->fake));

        expect($result->exitCode())->toBe(0)
            ->and(array_slice($commands, 0, 2))->toBe(['compose pull web', 'compose up -d --no-deps web'])
            ->and(implode("\n", $commands))->not->toContain('app')->not->toContain('worker')
            ->and(deployEnvValue($this->vps, 'FRONTEND_TAG'))->toBe('web-new')
            ->and(deployEnvValue($this->vps, 'BACKEND_TAG'))->toBe('old-sha')
            ->and(deployEnvValue($this->vps, 'SENTRY_RELEASE'))->toBe('old-sha');
    });

    it('para antes de recriar qualquer container e deixa o .env byte a byte igual: :dataset', function (string $failing, int $exitCode): void {
        $result = runDeploy($this->vps, $this->fake, ['backend', 'new-sha', '--registry-user', 'bot'], ['FAKE_FAIL' => $failing], 'ghcr-token');

        expect($result->exitCode())->toBe($exitCode)
            ->and(File::get("{$this->vps}/.env"))->toBe(DEPLOY_SERVER_ENV)
            ->and(implode("\n", fakeDockerCalls($this->fake)))->not->toContain('compose up');
    })->with([
        'login recusado' => ['login', 4],
        'pull recusado' => ['pull', 4],
        'migration falhou' => ['migrate', 5],
    ]);

    it('volta à tag anterior quando a nova não passa no health e sai com erro: :dataset', function (string $healthyTags, int $exitCode): void {
        $result = runDeploy($this->vps, $this->fake, ['backend', 'bad-sha'], ['FAKE_HEALTHY_TAGS' => $healthyTags]);
        $ups = array_values(array_filter(fakeDockerCalls($this->fake), fn (string $call): bool => str_starts_with($call, 'compose up')));

        expect($result->exitCode())->toBe($exitCode)
            ->and($ups)->toHaveCount(2)
            ->and($ups[1])->toContain('|effective=old-sha|')
            ->and(deployEnvValue($this->vps, 'BACKEND_TAG'))->toBe('old-sha')
            ->and(deployEnvValue($this->vps, 'SENTRY_RELEASE'))->toBe('old-sha');
    })->with([
        'a anterior responde' => ['old-sha', 6],
        'a anterior também reprova' => ['nenhuma', 7],
    ]);

    it('sem publicar, devolve o .env à config publicada mantendo a tag que outro serviço gravou no meio, e apaga o .prev: :dataset', function (array $args, array $scenario, string $stdin, int $exitCode): void {
        runWriteEnv($this->vps, '.env', "APP_ENV=production\nAPP_KEY=base64:secret\n");
        runDeploy($this->vps, $this->fake, ['web', 'web-new']);

        $result = runDeploy($this->vps, $this->fake, $args, $scenario, $stdin);

        expect($result->exitCode())->toBe($exitCode)
            ->and(deployEnvValue($this->vps, 'APP_KEY'))->toBe('base64:server')
            ->and(deployEnvValue($this->vps, 'FRONTEND_TAG'))->toBe('web-new')
            ->and(deployEnvValue($this->vps, 'BACKEND_TAG'))->toBe('old-sha')
            ->and(deployEnvValue($this->vps, 'SENTRY_RELEASE'))->toBe('old-sha')
            ->and(fileperms("{$this->vps}/.env") & 0777)->toBe(0600)
            ->and(glob("{$this->vps}/.env.*"))->toBe([]);
    })->with([
        'token vazio' => [['backend', 'new-sha', '--registry-user', 'bot'], [], '', 2],
        'login recusado' => [['backend', 'new-sha', '--registry-user', 'bot'], ['FAKE_FAIL' => 'login'], 'ghcr-token', 4],
        'pull recusado' => [['backend', 'new-sha'], ['FAKE_FAIL' => 'pull'], '', 4],
        'migration falhou' => [['backend', 'new-sha'], ['FAKE_FAIL' => 'migrate'], '', 5],
    ]);

    it('mantém a config nova e apaga o .prev quando publica', function (): void {
        runWriteEnv($this->vps, '.env', "APP_ENV=production\nAPP_KEY=base64:secret\n");

        $result = runDeploy($this->vps, $this->fake, ['backend', 'new-sha']);

        expect($result->exitCode())->toBe(0)
            ->and(deployEnvValue($this->vps, 'APP_KEY'))->toBe('base64:secret')
            ->and(deployEnvValue($this->vps, 'BACKEND_TAG'))->toBe('new-sha')
            ->and(glob("{$this->vps}/.env.*"))->toBe([]);
    });

    it('com um secret que derruba o serviço, recria com a config e a tag publicadas e sai 6: :dataset', function (string $tag): void {
        runWriteEnv($this->vps, '.env', "APP_ENV=production\nAPP_KEY=base64:quebrada\n");

        $result = runDeploy($this->vps, $this->fake, ['backend', $tag], ['FAKE_BROKEN_CONFIG' => 'APP_KEY=base64:quebrada']);
        $ups = array_values(array_filter(fakeDockerCalls($this->fake), fn (string $call): bool => str_starts_with($call, 'compose up')));

        expect($result->exitCode())->toBe(6)
            ->and($ups)->toHaveCount(2)
            ->and($ups[1])->toContain('|effective=old-sha|')
            ->and(File::get("{$this->fake}/running-config"))->toContain("APP_KEY=base64:server\n")
            ->and(deployEnvValue($this->vps, 'APP_KEY'))->toBe('base64:server')
            ->and(deployEnvValue($this->vps, 'BACKEND_TAG'))->toBe('old-sha')
            ->and(glob("{$this->vps}/.env.*"))->toBe([]);
    })->with([
        'tag nova' => ['new-sha'],
        'mesma tag publicada' => ['old-sha'],
    ]);

    it('no rollback do web, volta o web.env ao .prev e a FRONTEND_TAG à anterior, sem tocar no .env do backend', function (): void {
        runWriteEnv($this->vps, '.env', "APP_ENV=production\nAPP_KEY=base64:secret\n");
        runWriteEnv($this->vps, 'web.env', "PORT=3000\nAPI_URL=http://quebrada\n");

        $result = runDeploy($this->vps, $this->fake, ['web', 'web-new'], ['FAKE_BROKEN_CONFIG' => 'API_URL=http://quebrada']);

        expect($result->exitCode())->toBe(6)
            ->and(File::get("{$this->vps}/web.env"))->toBe(DEPLOY_SERVER_WEB_ENV)
            ->and(File::get("{$this->fake}/running-config"))->toBe(DEPLOY_SERVER_WEB_ENV)
            ->and(deployEnvValue($this->vps, 'FRONTEND_TAG'))->toBe('web-old')
            ->and(glob("{$this->vps}/web.env.*"))->toBe([])
            ->and(File::get("{$this->vps}/.env.prev"))->toBe(DEPLOY_SERVER_ENV)
            ->and(deployEnvValue($this->vps, 'APP_KEY'))->toBe('base64:secret');
    });

    it('no primeiro deploy, sem tag anterior, o rollback volta só a config e mantém a tag nova em vez de gravar uma vazia', function (): void {
        File::put("{$this->vps}/.env", "APP_ENV=production\nAPP_KEY=base64:server\n");
        runWriteEnv($this->vps, '.env', "APP_ENV=production\nAPP_KEY=base64:quebrada\n");

        $result = runDeploy($this->vps, $this->fake, ['backend', 'new-sha'], ['FAKE_BROKEN_CONFIG' => 'APP_KEY=base64:quebrada']);
        $ups = array_values(array_filter(fakeDockerCalls($this->fake), fn (string $call): bool => str_starts_with($call, 'compose up')));

        expect($result->exitCode())->toBe(6)
            ->and($ups)->toHaveCount(2)
            ->and($ups[1])->toContain('|effective=new-sha|')
            ->and(deployEnvValue($this->vps, 'APP_KEY'))->toBe('base64:server')
            ->and(deployEnvValue($this->vps, 'BACKEND_TAG'))->toBe('new-sha')
            ->and(glob("{$this->vps}/.env.*"))->toBe([]);
    });

    it('no primeiro deploy, sem tag anterior nem config para voltar, sai 7 depois de um up só', function (): void {
        File::put("{$this->vps}/.env", "APP_ENV=production\nAPP_KEY=base64:server\n");

        $result = runDeploy($this->vps, $this->fake, ['backend', 'bad-sha']);
        $ups = array_filter(fakeDockerCalls($this->fake), fn (string $call): bool => str_starts_with($call, 'compose up'));

        expect($result->exitCode())->toBe(7)
            ->and($ups)->toHaveCount(1)
            ->and(deployEnvValue($this->vps, 'BACKEND_TAG'))->toBe('bad-sha');
    });

    it('desiste com exit 3 sem falar com o docker quando outra publicação segura o lock além do prazo', function (): void {
        $lock = "{$this->vps}/.deploy.lock";
        $holder = Process::start(['bash', '-c', 'exec 9> "$0"; flock 9; exec sleep 30', $lock]);
        $deadline = microtime(true) + 5;
        while (Process::run(['flock', '-n', $lock, 'true'])->successful() && microtime(true) < $deadline) {
            usleep(50_000);
        }

        $result = runDeploy($this->vps, $this->fake, ['backend', 'new-sha'], ['DEPLOY_LOCK_TIMEOUT' => '1']);
        $holder->signal(SIGKILL);

        expect($result->exitCode())->toBe(3)
            ->and(fakeDockerCalls($this->fake))->toBe([])
            ->and(File::get("{$this->vps}/.env"))->toBe(DEPLOY_SERVER_ENV);
    });
});
