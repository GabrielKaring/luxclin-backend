<?php

declare(strict_types=1);

use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Random\Engine\Mt19937;
use Random\Randomizer;
use Symfony\Component\Yaml\Yaml;

const FAKE_YAML_MODULE = <<<'PY'
# Dublê do PyYAML, que o container dos testes não tem. Limite: o safe_load só lê JSON (que é YAML válido) e o
# ci.yml da fixture é gravado em JSON, então a chave on chega como texto e nunca como o True do YAML 1.1.
import json


def safe_load(stream):
    return json.load(stream)
PY;

const FAKE_PYTHON = <<<'BASH'
#!/usr/bin/env bash
# Dublê de entrada do python3: tira o -I só para o yaml.py do dublê entrar pelo PYTHONPATH. Limite: o resto do
# isolamento do -I (site do usuário, variáveis PYTHON*) não vale aqui.
args=()
for arg in "$@"; do [[ $arg == -I ]] || args+=("$arg"); done
PYTHONPATH="$FAKE_PYLIB" exec /usr/bin/python3 "${args[@]}"
BASH;

const FAKE_SSH = <<<'BASH'
#!/usr/bin/env bash
# Dublê do ssh: roda o comando remoto no bash local, com a entrada padrão repassada. Limites: não há rede nem
# outro host, a VPS é o mesmo sistema de arquivos, e o lado remoto põe FAKE_REMOTE_BIN na frente do PATH (é por
# ali que um tar da VPS falha).
printf '%s\n' "$*" >> "$FAKE_DIR/ssh.log"
while [[ $# -gt 0 && $1 != vps ]]; do shift; done
shift
PATH="${FAKE_REMOTE_BIN:+$FAKE_REMOTE_BIN:}$PATH" exec bash -c "$*"
BASH;

function deployWorkflow(): array
{
    return Yaml::parseFile(base_path('.github/workflows/deploy.yml'));
}

function deployWorkflowStepRunning(string $command): array
{
    $steps = array_values(array_filter(
        deployWorkflow()['jobs']['deploy']['steps'],
        fn (array $step): bool => str_contains($step['run'] ?? '', $command),
    ));

    expect($steps)->toHaveCount(1);

    return $steps[0];
}

function productionDockerfile(): string
{
    return file_get_contents(base_path('docker/prod/Dockerfile'));
}

function productionDockerfileArgs(): array
{
    preg_match_all('/^ARG (\w+)=(\S+)$/m', productionDockerfile(), $matches);

    return array_combine($matches[1], $matches[2]);
}

it('publica só o commit da main que passou no CI por push, e é esse SHA que vai para checkout, imagem e VPS', function (): void {
    $workflow = deployWorkflow();
    $trigger = $workflow['on']['workflow_run'];
    $job = $workflow['jobs']['deploy'];
    $checkout = array_values(array_filter($job['steps'], fn (array $step): bool => str_starts_with($step['uses'] ?? '', 'actions/checkout')));

    expect($trigger['workflows'])->toBe([Yaml::parseFile(base_path('.github/workflows/ci.yml'))['name']])
        ->and($trigger['types'])->toBe(['completed'])
        ->and($trigger['branches'])->toBe(['main'])
        ->and($job['if'])->toContain("github.event.workflow_run.conclusion == 'success'")
        ->and($job['if'])->toContain("github.event.workflow_run.event == 'push'")
        ->and($workflow['env']['SHA'])->toBe('${{ github.event.workflow_run.head_sha }}')
        ->and($checkout[0]['with']['ref'])->toBe('${{ env.SHA }}')
        ->and(deployWorkflowStepRunning('deploy.sh')['run'])->toContain("backend '\$SHA'")
        ->and(file_get_contents(base_path('.github/workflows/deploy.yml')))->not->toContain('github.sha');
});

it('confere se o commit ainda é a ponta da main depois do checkout e antes do build, e condiciona a ela todo passo seguinte que não seja limpeza', function (): void {
    $steps = deployWorkflow()['jobs']['deploy']['steps'];
    $index = fn (callable $match): int|false => array_search(true, array_map($match, $steps), true);
    $tip = $index(fn (array $step): bool => ($step['id'] ?? null) === 'tip');
    $checkout = $index(fn (array $step): bool => str_starts_with($step['uses'] ?? '', 'actions/checkout'));
    $build = $index(fn (array $step): bool => str_starts_with($step['uses'] ?? '', 'docker/build-push-action'));
    $after = array_slice($steps, $tip + 1);
    $cleanup = array_filter($after, fn (array $step): bool => ($step['if'] ?? null) === 'always()');

    expect($tip)->toBeInt()
        ->and($checkout)->toBeLessThan($tip)
        ->and($tip)->toBeLessThan($build)
        ->and($steps[$tip]['run'])->toContain('git ls-remote --exit-code origin refs/heads/main')
        ->and(array_column(array_diff_key($after, $cleanup), 'if'))
        ->toHaveCount(count($after) - count($cleanup))
        ->each->toBe("steps.tip.outputs.current == 'true'")
        ->and($cleanup)->each(fn ($step) => $step->run->toStartWith('rm -rf "$RUNNER_TEMP/'));
});

it('fala com a VPS só pela config de SSH do RUNNER_TEMP, sem tocar no ~/.ssh do runner', function (): void {
    $runs = implode("\n", array_column(deployWorkflow()['jobs']['deploy']['steps'], 'run'));
    preg_match_all('/\bssh\b(?! -F "\$SSH_CONFIG" vps )(?!-deploy)/', $runs, $bareSsh);

    expect($runs)->not->toMatch('#(~|\$HOME|\$\{HOME\})/\.ssh#')
        ->and(deployWorkflowStepRunning('known_hosts_deploy')['run'])->toContain('dir="$RUNNER_TEMP/ssh-deploy"')
        ->and($bareSsh[0])->toBe([]);
});

it('troca os arquivos da pilha só sob o lock das publicações, depois de recebê-los fora do diretório publicado', function (): void {
    $run = deployWorkflowStepRunning('tar -czf')['run'];
    preg_match("/tar -xzf - -C '([^']+)'/", $run, $extractTo);
    $incoming = $extractTo[1] ?? null;

    expect($incoming)->not->toBeNull()->not->toBe('$DEPLOY_PATH')
        ->and($run)->toMatch("/flock -w \\d+ '\\\$DEPLOY_PATH\/\\.deploy\\.lock' cp -a /")
        ->and($run)->toContain("cp -a '{$incoming}/.' '\$DEPLOY_PATH/'");
});

it('roda um deploy por vez sem cancelar o que está em curso, com runner trocável por variável', function (): void {
    $workflow = deployWorkflow();

    expect($workflow['concurrency']['cancel-in-progress'])->toBeFalse()
        ->and($workflow['jobs']['deploy']['runs-on'])->toStartWith('${{ vars.DEPLOY_RUNS_ON');
});

it('pede ao token só leitura do código e escrita de pacote, e confere a chave do host no SSH', function (): void {
    $sshConfig = deployWorkflowStepRunning('known_hosts_deploy')['run'];

    expect(deployWorkflow()['permissions'])->toBe(['contents' => 'read', 'packages' => 'write'])
        ->and($sshConfig)->toContain('StrictHostKeyChecking yes')
        ->and(file_get_contents(base_path('.github/workflows/deploy.yml')))->not->toMatch('/StrictHostKeyChecking\s*=?\s*(no|accept-new)/i');
});

it('copia para a VPS o compose, os scripts e toda pasta de docker/ que o compose de produção monta', function (): void {
    preg_match('/tar -czf - (.+?)\s*\|/s', deployWorkflowStepRunning('tar -czf')['run'], $match);
    $copied = preg_split('/[\s\\\\]+/', trim($match[1] ?? ''), -1, PREG_SPLIT_NO_EMPTY);

    $mounts = [];
    foreach (Yaml::parseFile(base_path('docker-compose.prod.yml'))['services'] as $service) {
        foreach ($service['volumes'] ?? [] as $volume) {
            if (str_starts_with($volume, './')) {
                $mounts[] = substr(explode(':', $volume)[0], 2);
            }
        }
    }
    $uncopied = array_filter($mounts, fn (string $mount): bool => ! array_filter(
        $copied,
        fn (string $path): bool => $mount === $path || str_starts_with($mount, "{$path}/"),
    ));

    expect($copied)->toContain('docker-compose.prod.yml')->toContain('deploy')
        ->and($mounts)->not->toBe([])
        ->and($uncopied)->toBe([]);
});

it('publica a imagem que o compose de produção roda no app e no worker', function (): void {
    $services = Yaml::parseFile(base_path('docker-compose.prod.yml'))['services'];
    $repository = fn (string $service): string => strstr($services[$service]['image'], ':', true);

    expect($repository('app'))->toBe(deployWorkflow()['env']['IMAGE'])
        ->and($repository('worker'))->toBe(deployWorkflow()['env']['IMAGE']);
});

it('fixa toda imagem externa do Dockerfile por digest e rotula a imagem final com o digest da base php', function (): void {
    $args = productionDockerfileArgs();
    preg_match_all('/^FROM (\S+)/m', productionDockerfile(), $froms);
    $stages = preg_match_all('/^FROM \S+ AS (\S+)/m', productionDockerfile(), $names) ? $names[1] : [];

    $external = array_values(array_filter(
        array_map(fn (string $image): string => preg_replace_callback('/\$\{(\w+)\}/', fn (array $arg): string => $args[$arg[1]] ?? '', $image), $froms[1]),
        fn (string $image): bool => $image !== 'scratch' && ! in_array($image, $stages, true),
    ));
    preg_match('/^FROM \$\{PHP_IMAGE\}@(\S+) AS php$/m', productionDockerfile(), $phpFrom);
    preg_match('/org\.opencontainers\.image\.base\.digest="([^"]+)"/', productionDockerfile(), $label);

    expect($external)->toHaveCount(3)
        ->each->toMatch('/@sha256:[0-9a-f]{64}$/')
        ->and($phpFrom[1] ?? null)->toBe('${PHP_IMAGE_DIGEST}')
        ->and($label[1] ?? null)->toBe('${PHP_IMAGE_DIGEST}')
        ->and(productionDockerfile())->toMatch('/^FROM base AS runtime\n(?:.*\n)*?ARG PHP_IMAGE_DIGEST$/m');
});

function runWorkflowStep(array $step, string $cwd, string $fake, array $env): ProcessResult
{
    $script = "{$fake}/step-".bin2hex(random_bytes(4)).'.sh';
    File::put($script, $step['run']);
    $workflow = deployWorkflow();
    $shell = match ($step['shell'] ?? $workflow['jobs']['deploy']['defaults']['run']['shell'] ?? $workflow['defaults']['run']['shell'] ?? null) {
        null => ['bash', '-e'],
        'bash' => ['bash', '--noprofile', '--norc', '-eo', 'pipefail'],
    };

    return Process::path($cwd)->env([
        'PATH' => "{$fake}/bin:".getenv('PATH'),
        'FAKE_DIR' => $fake,
        'FAKE_PYLIB' => "{$fake}/pylib",
        'GITHUB_OUTPUT' => "{$fake}/github-output",
        ...$env,
    ])->timeout(60)->run([...$shell, $script]);
}

function fixtureGit(string $dir, string ...$args): string
{
    $result = Process::path($dir)->env([
        'GIT_AUTHOR_NAME' => 'fixture', 'GIT_AUTHOR_EMAIL' => 'fixture@example.com',
        'GIT_COMMITTER_NAME' => 'fixture', 'GIT_COMMITTER_EMAIL' => 'fixture@example.com',
    ])->run(['git', '-c', 'init.defaultBranch=main', '-c', 'commit.gpgsign=false', ...$args]);

    expect($result->exitCode())->toBe(0, $result->errorOutput());

    return trim($result->output());
}

function fixtureCommit(string $work, array $files): string
{
    foreach ($files as $path => $content) {
        if ($content === null) {
            File::delete("{$work}/{$path}");
        } else {
            File::ensureDirectoryExists(dirname("{$work}/{$path}"));
            File::put("{$work}/{$path}", $content);
        }
    }
    fixtureGit($work, 'add', '-A');
    fixtureGit($work, 'commit', '-q', '-m', 'fixture');

    return fixtureGit($work, 'rev-parse', 'HEAD');
}

describe('guarda da ponta da main', function (): void {
    beforeEach(function (): void {
        $this->sandbox = sys_get_temp_dir().'/deploy-guard-'.bin2hex(random_bytes(6));
        $this->fake = "{$this->sandbox}/fake";
        $this->origin = "{$this->sandbox}/origin.git";
        $this->work = "{$this->sandbox}/work";
        $this->checkout = "{$this->sandbox}/checkout";

        File::ensureDirectoryExists("{$this->fake}/bin");
        File::ensureDirectoryExists("{$this->fake}/pylib");
        File::put("{$this->fake}/bin/python3", FAKE_PYTHON);
        chmod("{$this->fake}/bin/python3", 0755);
        File::put("{$this->fake}/pylib/yaml.py", FAKE_YAML_MODULE);
        File::ensureDirectoryExists($this->work);
        File::ensureDirectoryExists($this->checkout);

        $push = Yaml::parseFile(base_path('.github/workflows/ci.yml'))['on']['push'];
        $this->ciYml = json_encode(['name' => 'CI', 'on' => ['push' => $push]], JSON_PRETTY_PRINT)."\n";

        fixtureGit($this->sandbox, 'init', '-q', '--bare', $this->origin);
        fixtureGit($this->work, 'init', '-q');
        fixtureGit($this->work, 'remote', 'add', 'origin', "file://{$this->origin}");
        fixtureCommit($this->work, ['.github/workflows/ci.yml' => $this->ciYml, 'app/Service.php' => "<?php\n"]);
        $this->sha = fixtureCommit($this->work, ['app/Service.php' => "<?php\n// v2\n"]);
    });

    afterEach(function (): void {
        File::deleteDirectory($this->sandbox);
    });

    $checkoutAndRunGuard = function (array $after, ?string $originUrl = null, ?string $sha = null): array {
        foreach ($after as $files) {
            fixtureCommit($this->work, $files);
        }
        fixtureGit($this->work, 'push', '-q', 'origin', 'HEAD:refs/heads/main');

        fixtureGit($this->checkout, 'init', '-q');
        fixtureGit($this->checkout, 'remote', 'add', 'origin', "file://{$this->origin}");
        fixtureGit($this->checkout, 'fetch', '-q', '--no-tags', '--depth=1', 'origin', $this->sha);
        fixtureGit($this->checkout, 'checkout', '-q', '--detach', 'FETCH_HEAD');
        if ($originUrl !== null) {
            fixtureGit($this->checkout, 'remote', 'set-url', 'origin', $originUrl);
        }

        $result = runWorkflowStep(deployWorkflowStepRunning('git ls-remote'), $this->checkout, $this->fake, ['SHA' => $sha ?? $this->sha]);
        $output = file_exists("{$this->fake}/github-output") ? File::get("{$this->fake}/github-output") : '';

        return [$result, $output];
    };

    it('publica ou pula conforme o que mudou na main depois do commit, sempre verde: :dataset', function (array $after, string $current, string $annotation) use ($checkoutAndRunGuard): void {
        [$result, $output] = $checkoutAndRunGuard->call($this, $after);

        expect($result->exitCode())->toBe(0, $result->errorOutput())
            ->and($output)->toBe("current={$current}\n")
            ->and($result->output())->toContain($annotation);
    })->with([
        'o commit é a ponta' => [[], 'true', ''],
        'só Markdown na raiz depois' => [[['README.md' => "# x\n"]], 'true', '::notice'],
        'só Markdown em subpasta depois, em dois commits' => [[['docs/a.md' => "a\n"], ['docs/deep/b.md' => "b\n"]], 'true', '::notice'],
        'código depois' => [[['README.md' => "# x\n"], ['app/Service.php' => "<?php\n// v3\n"]], 'false', '::warning'],
        'a ponta muda o próprio ci.yml' => [[['.github/workflows/ci.yml' => "{\"name\": \"CI\", \"on\": {\"push\": {}}}\n"]], 'false', '::warning'],
    ]);

    it('fica vermelho sem decidir publicar quando não consegue ler a main ou o filtro do CI: :dataset', function (array $after, bool $unreachable) use ($checkoutAndRunGuard): void {
        [$result, $output] = $checkoutAndRunGuard->call($this, $after, $unreachable ? "file://{$this->sandbox}/sumiu.git" : null);

        expect($result->exitCode())->not->toBe(0)
            ->and($output)->not->toContain('current=true');
    })->with([
        'origin inalcançável' => [[['README.md' => "# x\n"]], true],
        'a ponta sem ci.yml' => [[['.github/workflows/ci.yml' => null]], false],
        'paths-ignore escalar na ponta' => [[['.github/workflows/ci.yml' => '{"name": "CI", "on": {"push": {"paths-ignore": "*.md"}}}']], false],
        'paths-ignore em mapa na ponta' => [[['.github/workflows/ci.yml' => '{"name": "CI", "on": {"push": {"paths-ignore": {"docs": "*.md"}}}}']], false],
    ]);

    it('fica vermelho com erro anotado, sem decidir entre publicar e pular, quando o git não consegue comparar: :dataset', function (array $after, ?string $sha) use ($checkoutAndRunGuard): void {
        [$result, $output] = $checkoutAndRunGuard->call($this, $after, sha: $sha);

        expect($result->exitCode())->not->toBe(0)
            ->and($output)->not->toContain('current=')
            ->and($result->output())->toContain('::error');
    })->with([
        'commit que o clone não conhece' => [[['README.md' => "# x\n"]], str_repeat('ab', 20)],
        'paths-ignore fora do repositório' => [[['.github/workflows/ci.yml' => '{"name": "CI", "on": {"push": {"paths-ignore": ["../fora"]}}}']], null],
    ]);
});

describe('cópia dos arquivos da pilha', function (): void {
    beforeEach(function (): void {
        $this->sandbox = sys_get_temp_dir().'/deploy-copy-'.bin2hex(random_bytes(6));
        $this->fake = "{$this->sandbox}/fake";
        $this->deployPath = "{$this->sandbox}/vps";

        File::ensureDirectoryExists("{$this->fake}/bin");
        File::ensureDirectoryExists("{$this->fake}/remote-bin");
        File::put("{$this->fake}/bin/ssh", FAKE_SSH);
        chmod("{$this->fake}/bin/ssh", 0755);
        File::put("{$this->fake}/remote-bin/tar", "#!/usr/bin/env bash\n/usr/bin/tar \"\$@\"\nexit 2\n");
        chmod("{$this->fake}/remote-bin/tar", 0755);
        File::ensureDirectoryExists($this->deployPath);
        chmod($this->deployPath, 0750);
    });

    afterEach(function (): void {
        File::deleteDirectory($this->sandbox);
    });

    $runCopy = function (?string $deployPath = null, array $env = [], ?string $cwd = null): ProcessResult {
        $deployPath ??= $this->deployPath;

        return runWorkflowStep(deployWorkflowStepRunning('tar -czf'), $cwd ?? base_path(), $this->fake, [
            'DEPLOY_PATH' => $deployPath,
            'INCOMING' => "{$deployPath}/.incoming-7-1",
            'SSH_CONFIG' => "{$this->fake}/ssh-config",
            ...$env,
        ]);
    };

    it('põe os arquivos no DEPLOY_PATH sem mudar o modo dele e sem deixar o diretório de chegada', function () use ($runCopy): void {
        $result = $runCopy->call($this);

        expect($result->exitCode())->toBe(0, $result->errorOutput())
            ->and(fileperms($this->deployPath) & 0777)->toBe(0750)
            ->and(File::get("{$this->deployPath}/docker-compose.prod.yml"))->toBe(File::get(base_path('docker-compose.prod.yml')))
            ->and("{$this->deployPath}/deploy/deploy.sh")->toBeFile()
            ->and(glob("{$this->deployPath}/.incoming-*"))->toBe([]);
    });

    it('fica vermelho sem deixar o diretório de chegada na VPS: :dataset', function (string $failure) use ($runCopy): void {
        $result = match ($failure) {
            'DEPLOY_PATH vazio' => $runCopy->call($this, ''),
            'extração falha na VPS' => $runCopy->call($this, env: ['FAKE_REMOTE_BIN' => "{$this->fake}/remote-bin"]),
            'cp falha sob o lock' => (function () use ($runCopy): ProcessResult {
                File::put("{$this->deployPath}/deploy", 'arquivo no lugar do diretório');

                return $runCopy->call($this);
            })->call($this),
        };

        expect($result->exitCode())->not->toBe(0)
            ->and(glob("{$this->deployPath}/.incoming-*"))->toBe([])
            ->and(file_exists("{$this->fake}/ssh.log"))->toBe($failure !== 'DEPLOY_PATH vazio');
    })->with(['DEPLOY_PATH vazio', 'extração falha na VPS', 'cp falha sob o lock']);

    it('fica vermelho sem publicar nada nem deixar o diretório de chegada quando o tar local não acha um dos caminhos', function () use ($runCopy): void {
        $checkout = "{$this->sandbox}/checkout";
        File::ensureDirectoryExists($checkout);
        File::copy(base_path('docker-compose.prod.yml'), "{$checkout}/docker-compose.prod.yml");
        File::copyDirectory(base_path('deploy'), "{$checkout}/deploy");
        File::copyDirectory(base_path('docker'), "{$checkout}/docker");
        File::deleteDirectory("{$checkout}/docker/scheduler");

        $result = $runCopy->call($this, cwd: $checkout);

        expect($result->exitCode())->not->toBe(0)
            ->and(array_diff(scandir($this->deployPath), ['.', '..']))->toBe([]);
    });
});

const FAKE_GH = <<<'BASH'
#!/usr/bin/env bash
# Dublê do gh: "api --paginate <versões>?per_page=100 --jq <programa>" lê as páginas de $FAKE_DIR/pages e
# "api --method DELETE <versões>/<id>" apaga uma versão. Limites: não confere token nem escopo, e o --jq só
# reproduz o programa que o passo usa hoje, página a página como o gh; outro programa sai com 64.
set -euo pipefail
printf 'gh %s\n' "$*" >> "$FAKE_DIR/gh.log"
[[ $1 == api ]] || exit 64
shift
if [[ $1 == --method ]]; then
    [[ $2 == DELETE && ${3%/*} == "$FAKE_VERSIONS_API" ]] || { echo 'HTTP 404: Not Found' >&2; exit 1; }
    grep -qx "${3##*/}" "$FAKE_DIR/ids" || { echo 'HTTP 404: Not Found' >&2; exit 1; }
    echo "${3##*/}" >> "$FAKE_DIR/deleted"
    exit 0
fi
[[ $1 == --paginate && $2 == "$FAKE_VERSIONS_API?per_page=100" && $3 == --jq ]] || { echo 'HTTP 404: Not Found' >&2; exit 1; }
[[ -z ${FAKE_LIST_FAIL:-} ]] || { echo 'HTTP 401: Bad credentials' >&2; exit 1; }
[[ $4 == '.[] | [.created_at, .id, .name, (.metadata.container.tags | join(","))] | @tsv' ]] || exit 64
for page in "$FAKE_DIR"/pages/*.json; do
    python3 -c 'import json, sys
for v in json.load(open(sys.argv[1])):
    print("\t".join([v["created_at"], str(v["id"]), v["name"], ",".join(v["metadata"]["container"]["tags"])]))' "$page"
done
BASH;

const FAKE_IMAGETOOLS = <<<'BASH'
#!/usr/bin/env bash
# Dublê do docker: só "buildx imagetools inspect --raw <imagem>@<digest>", com o manifesto de
# $FAKE_DIR/manifests/<digest>.json; digest sem manifesto falha como o registry. Limite: não autentica.
set -euo pipefail
printf 'docker %s\n' "$*" >> "$FAKE_DIR/docker.log"
[[ "$1 $2 $3 $4" == 'buildx imagetools inspect --raw' && ${5%@*} == "$FAKE_IMAGE" ]] || exit 64
[[ -z ${FAKE_INSPECT_FAIL:-} ]] || { echo 'ERROR: unexpected status 401' >&2; exit 1; }
[[ -f $FAKE_DIR/manifests/${5#*@}.json ]] || { echo "ERROR: ${5}: not found" >&2; exit 1; }
cat "$FAKE_DIR/manifests/${5#*@}.json"
BASH;

describe('limpeza do GHCR', function (): void {
    beforeEach(function (): void {
        $this->fake = sys_get_temp_dir().'/deploy-ghcr-'.bin2hex(random_bytes(6));

        File::ensureDirectoryExists("{$this->fake}/bin");
        File::ensureDirectoryExists("{$this->fake}/pages");
        File::ensureDirectoryExists("{$this->fake}/manifests");
        File::put("{$this->fake}/bin/gh", FAKE_GH);
        File::put("{$this->fake}/bin/docker", FAKE_IMAGETOOLS);
        chmod("{$this->fake}/bin/gh", 0755);
        chmod("{$this->fake}/bin/docker", 0755);
    });

    afterEach(function (): void {
        File::deleteDirectory($this->fake);
    });

    $publishDeploys = function (int $deploys, bool $orphan = false, string $order = 'mais nova primeiro'): void {
        $versions = [];
        $id = 5000;
        $version = function (string $digest, array $tags, string $createdAt) use (&$versions, &$id): void {
            $versions[] = ['id' => ++$id, 'name' => $digest, 'created_at' => $createdAt, 'metadata' => ['package_type' => 'container', 'container' => ['tags' => $tags]]];
        };

        if ($orphan) {
            $version('sha256:orfao', [], '2026-09-01T00:00:00Z');
        }
        for ($deploy = 1; $deploy <= $deploys; $deploy++) {
            $n = sprintf('%02d', $deploy);
            $createdAt = "2026-10-{$n}T12:00:00Z";
            $version("sha256:img{$n}", [], $createdAt);
            $version("sha256:att{$n}", [], $createdAt);
            $version("sha256:idx{$n}", ["sha{$n}"], $createdAt);
            File::put("{$this->fake}/manifests/sha256:idx{$n}.json", json_encode([
                'mediaType' => 'application/vnd.oci.image.index.v1+json',
                'manifests' => [['digest' => "sha256:img{$n}"], ['digest' => "sha256:att{$n}"]],
            ]));
        }

        $delivered = match ($order) {
            'mais nova primeiro' => array_reverse($versions),
            'mais antiga primeiro' => $versions,
            'embaralhada' => (new Randomizer(new Mt19937(99)))->shuffleArray($versions),
        };
        foreach (array_chunk($delivered, 16) as $page => $chunk) {
            File::put("{$this->fake}/pages/{$page}.json", json_encode($chunk));
        }
        File::put("{$this->fake}/ids", implode("\n", array_column($versions, 'id'))."\n");
        $this->digestsById = array_column($versions, 'name', 'id');
    };

    $runCleanup = function (string $sha, array $env = []): ProcessResult {
        $step = deployWorkflowStepRunning('imagetools inspect');
        $image = deployWorkflow()['env']['IMAGE'];
        [, $owner, $package] = explode('/', $image);

        return runWorkflowStep($step, $this->fake, $this->fake, [
            'IMAGE' => $image,
            'SHA' => $sha,
            'KEEP' => (string) $step['env']['KEEP'],
            'GH_TOKEN' => 'token-do-teste',
            'FAKE_IMAGE' => $image,
            'FAKE_VERSIONS_API' => "/users/{$owner}/packages/container/{$package}/versions",
            ...$env,
        ]);
    };

    $deletedDigests = function (): array {
        $ids = file_exists("{$this->fake}/deleted") ? file("{$this->fake}/deleted", FILE_IGNORE_NEW_LINES) : [];
        $digests = array_map(fn (string $id): string => $this->digestsById[(int) $id], $ids);
        sort($digests);

        return $digests;
    };

    it('mantém as 10 tags mais novas com a imagem e a atestação de cada uma e apaga o resto, inclusive versão órfã, com a API entregando as páginas :dataset', function (string $order) use ($publishDeploys, $runCleanup, $deletedDigests): void {
        $publishDeploys->call($this, 13, orphan: true, order: $order);

        $result = $runCleanup->call($this, 'sha13');

        expect($result->exitCode())->toBe(0, $result->errorOutput())
            ->and($deletedDigests->call($this))->toBe([
                'sha256:att01', 'sha256:att02', 'sha256:att03',
                'sha256:idx01', 'sha256:idx02', 'sha256:idx03',
                'sha256:img01', 'sha256:img02', 'sha256:img03',
                'sha256:orfao',
            ]);
    })->with([
        'da mais nova para a mais antiga' => ['mais nova primeiro'],
        'da mais antiga para a mais nova, com a publicada e as tags mais novas na última página' => ['mais antiga primeiro'],
        'embaralhadas entre as páginas' => ['embaralhada'],
    ]);

    it('fica vermelho sem apagar nada: :dataset', function (string $sha, array $env, string $reason) use ($publishDeploys, $runCleanup): void {
        $publishDeploys->call($this, 13, orphan: true);

        $result = $runCleanup->call($this, $sha, $env);

        expect($result->exitCode())->not->toBe(0)
            ->and($result->output().$result->errorOutput())->toContain($reason)
            ->and("{$this->fake}/deleted")->not->toBeFile();
    })->with([
        'SHA publicado fora das 10 tags mais novas' => ['sha02', [], '::error'],
        'SHA publicado ausente do registry' => ['sha99', [], '::error'],
        'listagem recusada' => ['sha13', ['FAKE_LIST_FAIL' => '1'], 'HTTP 401: Bad credentials'],
        'inspect de um índice recusado' => ['sha13', ['FAKE_INSPECT_FAIL' => '1'], 'ERROR: unexpected status 401'],
    ]);
});

it('fixa toda action do deploy pelo SHA de 40 hex do commit, com a tag em comentário', function (): void {
    preg_match_all('/^\s*(?:-\s*)?uses:\s*(.+?)\s*$/m', file_get_contents(base_path('.github/workflows/deploy.yml')), $matches);

    expect($matches[1])->not->toBeEmpty()
        ->each->toMatch('/^[\w.-]+\/[\w.\/-]+@[0-9a-f]{40}\s+#\s*v\d[\w.-]*$/');
});
