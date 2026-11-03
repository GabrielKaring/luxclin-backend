<?php

declare(strict_types=1);

use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;

const MAINTENANCE_SERVER_ENV = "APP_ENV=production\nBACKEND_TAG=sha3\nDB_PASSWORD=senha-do-banco\n";

const MAINTENANCE_FAKE_DOCKER = <<<'BASH'
#!/usr/bin/env bash
# Dublê do docker para os scripts de manutenção. Limites: não roda Postgres nem container. O banco é o
# arquivo databases (nome=conteúdo). O psql só entende o que os scripts mandam ao banco (DROP, CREATE,
# ALTER ... RENAME, a contagem de pg_database, \if sobre has_db, has_pre, put_back e keep_old) e não
# modela conexões abertas; um SELECT de várias linhas é avaliado na última. RENAME de nome que não
# existe ou para nome que existe falha como no Postgres, e FAKE_FAIL_RENAME=<de>><para> derruba um
# rename específico. O image ls lista as tags do repositório da mais nova para a mais antiga, como o
# docker. O "lock" de cada chamada diz se o lock das publicações estava preso naquele instante. O up só
# reprova com FAKE_FAIL=up, sem subir nada.
calls=$FAKE_DIR/calls.log
dbs=$FAKE_DIR/databases
if flock -n "$FAKE_LOCK" true; then lock=livre; else lock=preso; fi
printf 'docker %s|lock=%s|compose_file=%s\n' "$*" "$lock" "${COMPOSE_FILE:-}" >> "$calls"

db_has() { awk -F= -v n="$1" '$1 == n { found = 1 } END { exit !found }' "$dbs"; }
db_drop() { awk -F= -v n="$1" '$1 != n' "$dbs" > "$dbs.tmp"; mv "$dbs.tmp" "$dbs"; }
db_set() { db_drop "$1"; printf '%s=%s\n' "$1" "$2" >> "$dbs"; }
db_get() { awk -v n="$1" 'index($0, n "=") == 1 { print substr($0, length(n) + 2) }' "$dbs"; }
sql_error() { printf 'ERROR: %s\n' "$*" >&2; exit 3; }

run_psql() {
    local -A var=()
    local args=("$@") i line skip=0 has_db=0 has_pre=0 put_back=0 keep_old=0 names from to
    for ((i = 0; i < ${#args[@]}; i++)); do
        [[ ${args[i]} == -v ]] && var[${args[i + 1]%%=*}]=${args[i + 1]#*=}
    done
    while IFS= read -r line; do
        [[ $line == '\endif' ]] && { skip=0; continue; }
        ((skip)) && continue
        mapfile -t names < <(grep -o ':"[a-z_]*"' <<< "$line" | tr -d ':"')
        case $line in
            '\if :has_db') ((has_db)) || skip=1 ;;
            '\if :has_pre') ((has_pre)) || skip=1 ;;
            '\if :put_back') ((put_back)) || skip=1 ;;
            '\if :keep_old') ((keep_old)) || skip=1 ;;
            *'AS has_db \gset') db_has "${var[db]}" && has_db=1 ;;
            *'AS has_pre \gset') db_has "${var[pre]}" && has_pre=1 ;;
            *'AS put_back \gset') ! db_has "${var[db]}" && db_has "${var[pre]}" && put_back=1 ;;
            *'AS keep_old \gset') ! db_has "${var[pre]}" && db_has "${var[old]}" && keep_old=1 ;;
            "SELECT count(*) FROM pg_database WHERE datname = :'"*)
                names=("$(grep -o ":'[a-z_]*'" <<< "$line" | tr -d ":'")")
                if db_has "${var[${names[0]}]}"; then printf '1\n'; else printf '0\n'; fi ;;
            *'\gset') ;;
            'SELECT '* | '    '*) ;;
            'DROP DATABASE IF EXISTS '*) db_drop "${var[${names[0]}]}" ;;
            'CREATE DATABASE '*)
                db_has "${var[${names[0]}]}" && sql_error "database ${var[${names[0]}]} already exists"
                db_set "${var[${names[0]}]}" vazio ;;
            'ALTER DATABASE '*' RENAME TO '*)
                from=${var[${names[0]}]} to=${var[${names[1]}]}
                db_has "$from" || sql_error "database $from does not exist"
                db_has "$to" && sql_error "database $to already exists"
                [[ ${FAKE_FAIL_RENAME:-} == "$from>$to" ]] && sql_error "rename $from falhou"
                db_set "$to" "$(db_get "$from")"
                db_drop "$from"
                printf 'rename %s>%s\n' "$from" "$to" >> "$calls" ;;
            '') ;;
            *) printf 'dublê do psql não entende: %s\n' "$line" >&2; exit 98 ;;
        esac
    done
}

case "$*" in
    'compose exec -T pgsql sh -c '*pg_dump*)
        [[ ${FAKE_FAIL:-} == dump ]] && exit 1
        [[ ${FAKE_FAIL:-} == dump-ilegivel ]] && { printf 'corte no meio'; exit 0; }
        printf '%s' "$(db_get luxclin)" ;;
    'compose exec -T pgsql pg_restore --list')
        [[ $(head -c 5) == PGDMP ]] || exit 1 ;;
    'compose exec -T pgsql pg_restore '*)
        target=$(sed -n 's/.* -d \([^ ]*\) .*/\1/p' <<< "$*")
        db_has "$target" || exit 1
        db_set "$target" "$(cat)" ;;
    'compose exec -T pgsql printenv POSTGRES_DB' | 'compose exec -T pgsql printenv POSTGRES_USER') printf 'luxclin\n' ;;
    'compose exec '*' pgsql psql '*) shift 2; run_psql "$@" ;;
    'compose ps --status running --services '*)
        for service in $(cat "$FAKE_DIR/running"); do
            [[ " ${*:5} " == *" $service "* ]] && printf '%s\n' "$service"
        done ;;
    'compose stop '*)
        running=" $(cat "$FAKE_DIR/running") "
        for service in "${@:3}"; do running=${running// $service / }; done
        printf '%s' "$(xargs <<< "$running")" > "$FAKE_DIR/running" ;;
    'compose start '*) printf '%s' "$(xargs <<< "$(cat "$FAKE_DIR/running") ${*:3}")" > "$FAKE_DIR/running" ;;
    'compose --profile * config --images') cat "$FAKE_DIR/images" ;;
    'image ls --format {{.Tag}} '*) repository=${*: -1}; cat "$FAKE_DIR/tags/${repository//\//_}" 2> /dev/null ;;
    'image rm '* | 'image prune -f') ;;
    'compose run '*' nginx nginx -t') [[ ${FAKE_FAIL:-} != nginx-t ]] || exit 1 ;;
    'compose run '*'--entrypoint gosu pgsql postgres '*) [[ ${FAKE_FAIL:-} != postgres-conf ]] || exit 1 ;;
    'compose up '*) [[ ${FAKE_FAIL:-} != up ]] || exit 1 ;;
    *) exit 99 ;;
esac
BASH;

const MAINTENANCE_FAKE_RCLONE = <<<'BASH'
#!/usr/bin/env bash
# Dublê do rclone: o remote luxclin-backup: é o diretório bucket. Limites: só copyto, lsf e delete; o
# --include casa só o nome do arquivo, sem subpastas; outro remote qualquer falha.
printf 'rclone %s\n' "$*" >> "$FAKE_DIR/calls.log"
bucket=$FAKE_DIR/bucket
in_bucket() { [[ $1 == luxclin-backup:* ]] || exit 98; printf '%s/%s' "$bucket" "${1#luxclin-backup:}"; }
include= min_age=
args=()
while (($# > 0)); do
    case $1 in
        --include) include=$2; shift 2 ;;
        --min-age) min_age=${2%d}; shift 2 ;;
        --files-only) shift ;;
        *) args+=("$1"); shift ;;
    esac
done
case ${args[0]} in
    copyto)
        if [[ ${args[1]} == luxclin-backup:* ]]; then
            source_file=$(in_bucket "${args[1]}")
            [[ -f $source_file ]] && cp "$source_file" "${args[2]}"
            exit 0
        fi
        [[ ${FAKE_FAIL:-} != upload ]] || exit 1
        cp "${args[1]}" "$(in_bucket "${args[2]}")" ;;
    lsf)
        in_bucket "${args[1]}" > /dev/null
        find "$bucket" -maxdepth 1 -type f -name "${include:-*}" -printf '%f\n' ;;
    delete)
        [[ ${FAKE_FAIL:-} != delete ]] || exit 1
        in_bucket "${args[1]}" > /dev/null
        find "$bucket" -maxdepth 1 -type f -name "${include:-*}" -mmin +$((min_age * 1440)) -delete ;;
    *) exit 99 ;;
esac
BASH;

const MAINTENANCE_FAKE_AGE = <<<'BASH'
#!/usr/bin/env bash
# Dublê do age. Limites: não criptografa de verdade. A identidade AGE-SECRET-KEY-1<X> abre o que foi
# cifrado para age1<x> (a pública é a privada em minúsculas, no lugar da derivação real); o cifrado é o
# cabeçalho com uma linha "-> X25519 <pública>" por destinatário e o conteúdo em base64. Só -R, -i, -d e
# -o; destinatário que não começa com age1 é recusado, como no age.
printf 'age %s\n' "$*" >> "$FAKE_DIR/calls.log"
decrypt=0 out= input= recipients=() identities=()
while (($# > 0)); do
    case $1 in
        -d) decrypt=1; shift ;;
        -R) [[ -r $2 ]] || exit 1; mapfile -t -O "${#recipients[@]}" recipients < <(grep -v -e '^#' -e '^$' "$2"); shift 2 ;;
        -i) [[ -r $2 ]] || exit 1; mapfile -t identities < <(grep '^AGE-SECRET-KEY-1' "$2"); shift 2 ;;
        -o) out=$2; shift 2 ;;
        -*) exit 99 ;;
        *) input=$1; shift ;;
    esac
done
[[ -n $out && -r $input ]] || exit 99
if ((!decrypt)); then
    ((${#recipients[@]} > 0)) || exit 1
    for recipient in "${recipients[@]}"; do [[ $recipient == age1* ]] || exit 1; done
    { printf 'age-encryption.org/v1\n'; printf -- '-> X25519 %s\n' "${recipients[@]}"; printf -- '---\n'; base64 -w0 < "$input"; } > "$out"
    exit 0
fi
[[ $(head -n 1 "$input") == age-encryption.org/v1 ]] || exit 1
for identity in "${identities[@]}"; do
    public=age1${identity#AGE-SECRET-KEY-1}
    if sed '/^---$/q' "$input" | grep -qxF -- "-> X25519 ${public,,}"; then
        sed '1,/^---$/d' "$input" | base64 -d > "$out"
        exit 0
    fi
done
printf 'age: error: no identity matched any of the recipients\n' >&2
exit 1
BASH;

const BACKUP_RECIPIENT = 'age1chavedobackup';

const BACKUP_IDENTITY = "# public key: age1chavedobackup\nAGE-SECRET-KEY-1CHAVEDOBACKUP\n";

const OTHER_IDENTITY = "# public key: age1outrachave\nAGE-SECRET-KEY-1OUTRACHAVE\n";

const PLAIN_OLD_DUMP = 'luxclin-20260901T033000Z.dump';

const OLD_DUMP = 'luxclin-20260902T033000Z.dump.age';

const DUMP_DAY_13 = 'luxclin-20261013T033000Z.dump.age';

const DUMP_DAY_14 = 'luxclin-20261014T033000Z.dump.age';

beforeEach(function (): void {
    $this->sandbox = sys_get_temp_dir().'/manutencao-'.bin2hex(random_bytes(6));
    $this->vps = "{$this->sandbox}/vps";
    $this->fake = "{$this->sandbox}/fake";

    File::copyDirectory(base_path('deploy'), "{$this->vps}/deploy");
    File::put("{$this->vps}/.env", MAINTENANCE_SERVER_ENV);
    foreach (['bin', 'bucket', 'tags', 'tmp'] as $dir) {
        File::ensureDirectoryExists("{$this->fake}/{$dir}");
    }
    File::put("{$this->fake}/bin/docker", MAINTENANCE_FAKE_DOCKER);
    File::put("{$this->fake}/bin/rclone", MAINTENANCE_FAKE_RCLONE);
    File::put("{$this->fake}/bin/age", MAINTENANCE_FAKE_AGE);
    foreach (['docker', 'rclone', 'age'] as $tool) {
        chmod("{$this->fake}/bin/{$tool}", 0755);
    }
    File::put("{$this->fake}/databases", "luxclin=PGDMP producao\n");
    File::put("{$this->fake}/running", 'app worker');
});

afterEach(function (): void {
    File::deleteDirectory($this->sandbox);
});

function maintenanceProcess(string $vps, string $fake, array $scenario = []): PendingProcess
{
    return Process::env([
        'PATH' => "{$fake}/bin:".getenv('PATH'),
        'FAKE_DIR' => $fake,
        'FAKE_LOCK' => "{$vps}/.deploy.lock",
        'TMPDIR' => "{$fake}/tmp",
        'DEPLOY_LOCK_TIMEOUT' => '1',
        ...$scenario,
    ])->timeout(60);
}

function runMaintenance(string $vps, string $fake, string $script, array $args = [], array $scenario = []): ProcessResult
{
    return maintenanceProcess($vps, $fake, $scenario)->run(['bash', "{$vps}/deploy/{$script}", ...$args]);
}

function runBootstrapFunctions(string $vps, string $snippet): ProcessResult
{
    $doubles = <<<'BASH'
        # Dublê do read_as: lê como o usuário do teste, sem runuser; não prova que a leitura é feita como
        # o usuário de deploy.
        read_as() { cat "$2"; }
        # Dublê do require_private_file: aceita qualquer arquivo; dono root e modo 600 não são exercitados.
        require_private_file() { :; }
        BASH;

    return Process::timeout(60)->run(['bash', '-c', "source {$vps}/deploy/bootstrap-funcoes.sh\n{$doubles}\n{$snippet}"]);
}

function maintenanceCalls(string $fake): array
{
    return file_exists("{$fake}/calls.log") ? file("{$fake}/calls.log", FILE_IGNORE_NEW_LINES) : [];
}

function firstCallIndex(array $calls, string $prefix): int|false
{
    foreach ($calls as $index => $call) {
        if (str_starts_with($call, $prefix)) {
            return $index;
        }
    }

    return false;
}

function putInBucket(string $fake, string $name, string $content, int $daysOld): void
{
    File::put("{$fake}/bucket/{$name}", $content);
    touch("{$fake}/bucket/{$name}", time() - $daysOld * 86400);
}

function ageEncrypted(string $content, string $recipient): string
{
    return "age-encryption.org/v1\n-> X25519 {$recipient}\n---\n".base64_encode($content);
}

function bucketContents(string $fake): array
{
    $files = [];
    foreach (File::files("{$fake}/bucket") as $file) {
        $files[$file->getFilename()] = $file->getContents();
    }
    ksort($files);

    return $files;
}

function fakeDatabases(string $fake): array
{
    $databases = [];
    foreach (file("{$fake}/databases", FILE_IGNORE_NEW_LINES) as $line) {
        [$name, $content] = explode('=', $line, 2);
        $databases[$name] = $content;
    }
    ksort($databases);

    return $databases;
}

describe('backup.sh', function (): void {
    beforeEach(function (): void {
        File::put("{$this->vps}/backup.age-recipients", "# chave de backup de 2026\n".BACKUP_RECIPIENT."\n");
        putInBucket($this->fake, PLAIN_OLD_DUMP, 'PGDMP velho em claro', 41);
        putInBucket($this->fake, OLD_DUMP, ageEncrypted('PGDMP velho', BACKUP_RECIPIENT), 40);
        putInBucket($this->fake, DUMP_DAY_14, ageEncrypted('PGDMP ontem', BACKUP_RECIPIENT), 1);
        putInBucket($this->fake, 'notas.txt', 'fora do padrão', 40);
    });

    it('envia só o dump cifrado para a chave pública, gerado sob o lock e conferido pelo pg_restore, depois apaga só os dumps com mais de 30 dias, sem dump em claro no tmp nem segredo em argumento ou no log', function (): void {
        $result = runMaintenance($this->vps, $this->fake, 'backup.sh');
        $calls = maintenanceCalls($this->fake);
        $bucket = bucketContents($this->fake);
        $sent = array_values(array_diff(array_keys($bucket), [DUMP_DAY_14, 'notas.txt']));

        expect($result->exitCode())->toBe(0)
            ->and($sent)->toHaveCount(1)
            ->and($sent[0])->toMatch('/^luxclin-\d{8}T\d{6}Z\.dump\.age$/')
            ->and($bucket[$sent[0]])->toBe(ageEncrypted('PGDMP producao', BACKUP_RECIPIENT))
            ->and($bucket)->not->toHaveKey(OLD_DUMP)->not->toHaveKey(PLAIN_OLD_DUMP)->toHaveKey(DUMP_DAY_14)->toHaveKey('notas.txt')
            ->and($calls[firstCallIndex($calls, 'docker compose exec -T pgsql sh -c')])->toContain('pg_dump')->toContain('|lock=preso|')
            ->and(firstCallIndex($calls, 'docker compose exec -T pgsql sh -c'))
            ->toBeLessThan(firstCallIndex($calls, 'docker compose exec -T pgsql pg_restore --list'))
            ->and(firstCallIndex($calls, 'docker compose exec -T pgsql pg_restore --list'))
            ->toBeLessThan(firstCallIndex($calls, 'rclone copyto'))
            ->and(File::files("{$this->fake}/tmp"))->toBe([])
            ->and(File::directories("{$this->fake}/tmp"))->toBe([])
            ->and(implode("\n", $calls).File::get("{$this->vps}/deploy.log").$result->output().$result->errorOutput())
            ->not->toContain('senha-do-banco');
    });

    it('sai 2 sem gerar nem enviar dump quando não há chave pública do age: :dataset', function (?string $recipients): void {
        if ($recipients === null) {
            File::delete("{$this->vps}/backup.age-recipients");
        } else {
            File::put("{$this->vps}/backup.age-recipients", $recipients);
        }
        $before = bucketContents($this->fake);

        $result = runMaintenance($this->vps, $this->fake, 'backup.sh');

        expect($result->exitCode())->toBe(2)
            ->and(bucketContents($this->fake))->toBe($before)
            ->and(maintenanceCalls($this->fake))->toBe([]);
    })->with([
        'sem o arquivo' => [null],
        'arquivo só com comentário' => ["# a chave entra aqui\n"],
    ]);

    it('sai com o código da etapa que falhou e só apaga dumps velhos depois de um envio que deu certo: :dataset', function (string $failing, int $exitCode, bool $sent): void {
        $result = runMaintenance($this->vps, $this->fake, 'backup.sh', scenario: ['FAKE_FAIL' => $failing]);
        $bucket = array_keys(bucketContents($this->fake));

        expect($result->exitCode())->toBe($exitCode)
            ->and($bucket)->toContain(OLD_DUMP)
            ->and(count($bucket))->toBe($sent ? 5 : 4)
            ->and(File::get("{$this->vps}/deploy.log"))->toContain('ERRO');
    })->with([
        'pg_dump falhou' => ['dump', 4, false],
        'dump ilegível pelo pg_restore' => ['dump-ilegivel', 4, false],
        'envio recusado' => ['upload', 5, false],
        'limpeza recusada' => ['delete', 6, true],
    ]);
});

describe('restore.sh', function (): void {
    beforeEach(function (): void {
        putInBucket($this->fake, DUMP_DAY_13, ageEncrypted('PGDMP dia 13', BACKUP_RECIPIENT), 2);
        putInBucket($this->fake, DUMP_DAY_14, ageEncrypted('PGDMP dia 14', BACKUP_RECIPIENT), 1);
        $this->identity = "{$this->sandbox}/operador/backup.key";
        File::ensureDirectoryExists(dirname($this->identity));
        File::put($this->identity, BACKUP_IDENTITY);
        chmod($this->identity, 0600);
    });

    it('recusa sem tocar em banco nem em container: :dataset', function (array $args, bool $withIdentity): void {
        $result = runMaintenance($this->vps, $this->fake, 'restore.sh', $withIdentity ? ['--identity', $this->identity, ...$args] : $args);
        $calls = implode("\n", maintenanceCalls($this->fake));

        expect($result->exitCode())->toBe(2)
            ->and(fakeDatabases($this->fake))->toBe(['luxclin' => 'PGDMP producao'])
            ->and(File::get("{$this->fake}/running"))->toBe('app worker')
            ->and($calls)->not->toContain('compose stop')->not->toContain('rename')->not->toContain('pg_restore -U');
    })->with([
        'sem --confirm e fora de terminal' => [[], true],
        '--confirm com outro dump' => [['--confirm', DUMP_DAY_13], true],
        'sem --identity' => [['--confirm', DUMP_DAY_14], false],
    ]);

    it('no terminal, recusa a resposta errada na hora mesmo com o lock das publicações preso', function (): void {
        $lock = fopen("{$this->vps}/.deploy.lock", 'c');
        flock($lock, LOCK_EX);

        $command = implode(' ', array_map('escapeshellarg', ['bash', "{$this->vps}/deploy/restore.sh", '--identity', $this->identity]));
        $result = maintenanceProcess($this->vps, $this->fake, ['DEPLOY_LOCK_TIMEOUT' => '5'])
            ->input("outro_banco\n")
            ->run(['script', '-qec', $command, '/dev/null']);

        flock($lock, LOCK_UN);
        fclose($lock);

        expect($result->exitCode())->toBe(2)
            ->and(File::get("{$this->vps}/deploy.log"))->toContain('confirmação recusada')->not->toContain('aguardando')
            ->and(fakeDatabases($this->fake))->toBe(['luxclin' => 'PGDMP producao']);
    });

    it('com uma identidade que não abre o dump, sai 4 sem parar o app, sem criar banco e sem deixar o dump no tmp', function (): void {
        File::put($this->identity, OTHER_IDENTITY);

        $result = runMaintenance($this->vps, $this->fake, 'restore.sh', ['--identity', $this->identity, '--confirm', DUMP_DAY_14]);

        expect($result->exitCode())->toBe(4)
            ->and(fakeDatabases($this->fake))->toBe(['luxclin' => 'PGDMP producao'])
            ->and(File::get("{$this->fake}/running"))->toBe('app worker')
            ->and(implode("\n", maintenanceCalls($this->fake)))->not->toContain('compose stop')
            ->and(File::files("{$this->fake}/tmp"))->toBe([])
            ->and(File::directories("{$this->fake}/tmp"))->toBe([]);
    });

    it('confirmado, restaura o dump mais recente num banco à parte com o app no ar, troca os bancos com o app parado, guarda o anterior como _antes_restore e sobe só o que estava rodando: :dataset', function (string $databases): void {
        File::put("{$this->fake}/databases", $databases);
        File::put("{$this->fake}/running", 'app');

        $result = runMaintenance($this->vps, $this->fake, 'restore.sh', ['--identity', $this->identity, '--confirm', DUMP_DAY_14]);
        $calls = maintenanceCalls($this->fake);

        expect($result->exitCode())->toBe(0)
            ->and(fakeDatabases($this->fake))->toBe(['luxclin' => 'PGDMP dia 14', 'luxclin_antes_restore' => 'PGDMP producao'])
            ->and(File::get("{$this->fake}/running"))->toBe('app')
            ->and(array_values(array_filter($calls, fn (string $call): bool => preg_match('/^docker compose (stop|start) /', $call) === 1)))
            ->toHaveCount(2)
            ->and(firstCallIndex($calls, 'docker compose exec -T pgsql pg_restore -U'))->toBeLessThan(firstCallIndex($calls, 'docker compose stop app|'))
            ->and(firstCallIndex($calls, 'docker compose stop app|'))->toBeLessThan(firstCallIndex($calls, 'rename luxclin>luxclin_antes_restore'))
            ->and(firstCallIndex($calls, 'rename luxclin>luxclin_antes_restore'))->toBeLessThan(firstCallIndex($calls, 'rename luxclin_restore>luxclin'))
            ->and(firstCallIndex($calls, 'rename luxclin_restore>luxclin'))->toBeLessThan(firstCallIndex($calls, 'docker compose start app|'))
            ->and(File::directories("{$this->fake}/tmp"))->toBe([]);
    })->with([
        'primeiro restore' => ["luxclin=PGDMP producao\n"],
        'com o _antes_restore de um restore anterior' => ["luxclin=PGDMP producao\nluxclin_antes_restore=PGDMP de antes\n"],
    ]);

    it('quando a troca falha, devolve o banco em uso e o _antes_restore que já existia aos nomes de antes, sobe app e worker de novo e sai 6: :dataset', function (string $databases, string $failingRename, array $expected): void {
        File::put("{$this->fake}/databases", $databases);

        $result = runMaintenance($this->vps, $this->fake, 'restore.sh', ['--identity', $this->identity, '--confirm', DUMP_DAY_14], ['FAKE_FAIL_RENAME' => $failingRename]);
        $after = fakeDatabases($this->fake);
        unset($after['luxclin_restore']);

        expect($result->exitCode())->toBe(6)
            ->and($after)->toBe($expected)
            ->and(File::get("{$this->fake}/running"))->toBe('app worker');
    })->with([
        'sem _antes_restore, na segunda troca' => ["luxclin=PGDMP producao\n", 'luxclin_restore>luxclin', ['luxclin' => 'PGDMP producao']],
        'com _antes_restore, na terceira troca' => [
            "luxclin=PGDMP producao\nluxclin_antes_restore=PGDMP de antes\n",
            'luxclin_restore>luxclin',
            ['luxclin' => 'PGDMP producao', 'luxclin_antes_restore' => 'PGDMP de antes'],
        ],
        'com _antes_restore, na troca do banco em uso' => [
            "luxclin=PGDMP producao\nluxclin_antes_restore=PGDMP de antes\n",
            'luxclin>luxclin_antes_restore',
            ['luxclin' => 'PGDMP producao', 'luxclin_antes_restore' => 'PGDMP de antes'],
        ],
    ]);
});

it('prune-images.sh mantém de cada imagem do compose a tag em uso e a mais nova entre as outras, e remove o resto', function (): void {
    File::put("{$this->fake}/images", "ghcr.io/luxclin/backend:sha3\nghcr.io/luxclin/backend:sha3\nghcr.io/luxclin/web:w3\nnginx:1.28.0-alpine\n");
    File::put("{$this->fake}/tags/ghcr.io_luxclin_backend", "sha4\nsha3\nsha2\nsha1\n<none>\n");
    File::put("{$this->fake}/tags/ghcr.io_luxclin_web", "w3\nw2\nw1\n");
    File::put("{$this->fake}/tags/nginx", "1.28.0-alpine\n");

    $result = runMaintenance($this->vps, $this->fake, 'prune-images.sh');
    $removed = array_values(array_filter(maintenanceCalls($this->fake), fn (string $call): bool => str_starts_with($call, 'docker image rm ')));

    expect($result->exitCode())->toBe(0)
        ->and(array_map(fn (string $call): string => strstr($call, '|', true), $removed))->toEqualCanonicalizing([
            'docker image rm ghcr.io/luxclin/backend:sha2',
            'docker image rm ghcr.io/luxclin/backend:sha1',
            'docker image rm ghcr.io/luxclin/web:w1',
        ])
        ->and(firstCallIndex(maintenanceCalls($this->fake), 'docker image prune -f'))->not->toBeFalse();
});

it('recreate.sh só recria o serviço com --force-recreate quando a configuração dele passa, e só grava o carimbo do nginx quando ele fica de pé: :dataset', function (string $service, ?string $failing, int $exitCode, bool $recreated): void {
    $result = runMaintenance($this->vps, $this->fake, 'recreate.sh', [$service], $failing === null ? [] : ['FAKE_FAIL' => $failing]);
    $calls = maintenanceCalls($this->fake);
    $ups = array_values(array_filter($calls, fn (string $call): bool => str_starts_with($call, 'docker compose up ')));

    expect($result->exitCode())->toBe($exitCode)
        ->and($ups)->toHaveCount($recreated ? 1 : 0)
        ->and(file_exists("{$this->vps}/.nginx-config.sha256"))->toBe($service === 'nginx' && $exitCode === 0);
    if ($recreated) {
        expect(strstr($ups[0], '|', true))->toContain(' --force-recreate ')->toEndWith(" {$service}");
    }
    if ($exitCode === 2) {
        expect($calls)->toBe([]);
    }
})->with([
    'nginx com nginx -t reprovando' => ['nginx', 'nginx-t', 4, false],
    'pgsql com postgresql.conf reprovado' => ['pgsql', 'postgres-conf', 4, false],
    'nginx com configuração válida' => ['nginx', null, 0, true],
    'nginx que não fica de pé' => ['nginx', 'up', 5, true],
    'pgsql com configuração válida' => ['pgsql', null, 0, true],
    'redis' => ['redis', null, 0, true],
    'serviço fora de nginx, pgsql e redis' => ['app', null, 2, false],
]);

it('recreate.sh nginx sai 6 e registra no log quando recria o nginx mas não consegue gravar o carimbo', function (): void {
    File::ensureDirectoryExists("{$this->vps}/.nginx-config.sha256");

    $result = runMaintenance($this->vps, $this->fake, 'recreate.sh', ['nginx']);
    $ups = array_filter(maintenanceCalls($this->fake), fn (string $call): bool => str_starts_with($call, 'docker compose up '));

    expect($result->exitCode())->toBe(6)
        ->and($ups)->toHaveCount(1)
        ->and(File::get("{$this->vps}/deploy.log"))->toContain('nginx recriado e de pé, mas o carimbo');
});

describe('bootstrap.sh', function (): void {
    beforeEach(function (): void {
        $script = File::get("{$this->vps}/deploy/bootstrap.sh");
        $functions = preg_replace('/^main "\$@"; exit\s*\z/m', '', $script, -1, $replaced);
        expect($replaced)->toBe(1);
        File::put("{$this->vps}/deploy/bootstrap-funcoes.sh", $functions);
    });

    it('recusa o DEPLOY_PATH que é ou fica dentro de diretório do sistema e aceita o que fica fora: :dataset', function (string $path, int $exitCode): void {
        File::put("{$this->sandbox}/bootstrap.env", "OPERATOR_USER=gabriel\nDEPLOY_PUBKEY=ssh-ed25519 AAAA deploy\nOPERATOR_PUBKEY=ssh-ed25519 BBBB gabriel\nDEPLOY_PATH={$path}\n");

        $result = runBootstrapFunctions($this->vps, <<<BASH
            CONFIG={$this->sandbox}/bootstrap.env
            load_config
            BASH);

        expect($result->exitCode())->toBe($exitCode);
    })->with([
        'a raiz' => ['/', 2],
        '/etc' => ['/etc', 2],
        '/opt, inteiro' => ['/opt', 2],
        'dentro de /usr' => ['/usr/local/luxclin', 2],
        'dentro de /var' => ['/var/lib/luxclin', 2],
        'a home de um usuário' => ['/home/deploy', 2],
        'dentro de /opt' => ['/opt/luxclin', 0],
        'dentro de /srv' => ['/srv/luxclin', 0],
        'dentro da home de um usuário' => ['/home/deploy/luxclin', 0],
    ]);

    it('monta o cron com os modelos do repositório: só linhas de job, com o usuário de deploy e sem marcador por trocar', function (): void {
        File::copyDirectory(base_path('docker/scheduler'), "{$this->vps}/docker/scheduler");
        File::copyDirectory(base_path('docker/certbot'), "{$this->vps}/docker/certbot");

        $result = runBootstrapFunctions($this->vps, <<<BASH
            DEPLOY_USER=deploy DEPLOY_PATH={$this->vps}
            render_cron docker/scheduler/luxclin.cron
            render_cron docker/certbot/renew.cron
            render_cron deploy/maintenance.cron
            render_cron deploy/backup.cron
            BASH);
        $lines = explode("\n", trim($result->output()));

        expect($result->exitCode())->toBe(0)
            ->and($lines)->toHaveCount(4)
            ->each->toMatch('/^(\S+\s+){5}deploy \S/')
            ->and($result->output())->not->toContain('<')->toContain("cd {$this->vps} &&")
            ->toContain("{$this->vps}/deploy/backup.sh")->toContain("{$this->vps}/deploy/prune-images.sh")
            ->toContain('exec -T app php artisan schedule:run');
    });

    it('recusa com 4 o modelo de cron com linha que não é job de cinco campos: :dataset', function (string $line): void {
        File::put("{$this->vps}/deploy/maintenance.cron", "# modelo\n30 3 * * * <DIR_DO_DEPLOY>/deploy/backup.sh\n{$line}\n");

        $result = runBootstrapFunctions($this->vps, <<<BASH
            DEPLOY_USER=deploy DEPLOY_PATH={$this->vps}
            render_cron deploy/maintenance.cron
            BASH);

        expect($result->exitCode())->toBe(4)
            ->and($result->output())->toBe('');
    })->with([
        '@reboot' => ['@reboot <DIR_DO_DEPLOY>/deploy/backup.sh'],
        'variável de ambiente' => ['MAILTO=root'],
    ]);

    $cronInSandbox = function (): void {
        File::copyDirectory(base_path('docker/scheduler'), "{$this->vps}/docker/scheduler");
        File::copyDirectory(base_path('docker/certbot'), "{$this->vps}/docker/certbot");
        $functions = str_replace('readonly CRON_FILE=/etc/cron.d/luxclin', "readonly CRON_FILE={$this->sandbox}/cron.d-luxclin", File::get("{$this->vps}/deploy/bootstrap-funcoes.sh"), $replaced);
        expect($replaced)->toBe(1);
        File::put("{$this->vps}/deploy/bootstrap-funcoes.sh", $functions);
    };

    $installCrons = function (string $config): array {
        File::put("{$this->sandbox}/bootstrap.env", $config);

        $result = runBootstrapFunctions($this->vps, <<<BASH
            # Dublê do write_as: grava como o usuário do teste, sem runuser nem chown.
            write_as() { mkdir -p "\$(dirname "\$2")"; cat > "\$2"; }
            # Dublê do as_deploy: o bucket sempre existe e aceita a credencial; não fala com o rclone.
            as_deploy() { :; }
            # Dublê do age: aceita toda chave que passou pela regex do bootstrap; não valida a chave de fato.
            age() { :; }
            CONFIG={$this->sandbox}/bootstrap.env DEPLOY_USER=deploy DEPLOY_HOME={$this->sandbox}/home DEPLOY_PATH={$this->vps}
            configure_backup_remote
            configure_backup_recipient
            install_crons
            BASH);

        expect($result->exitCode())->toBe(0, $result->errorOutput());

        return [File::get("{$this->sandbox}/cron.d-luxclin"), $result->errorOutput()];
    };

    $backupBucket = "BACKUP_S3_ENDPOINT=https://conta.r2.cloudflarestorage.com\nBACKUP_S3_ACCESS_KEY_ID=id\nBACKUP_S3_SECRET_ACCESS_KEY=segredo\nBACKUP_S3_BUCKET=luxclin-db-backup\n";
    $backupKey = "BACKUP_AGE_RECIPIENT=age1ql3z7hjy54pw3hyww5ayyfg7zqgvc7w3j2elw8zmrj2kg5sfn9aqmcac8p\n";

    it('instala o cron do backup só com o bucket e a chave pública configurados, e sempre o da limpeza de imagens: :dataset', function (string $config, bool $withBackup) use ($cronInSandbox, $installCrons): void {
        $cronInSandbox->call($this);
        [$cron, $log] = $installCrons->call($this, $config);

        expect($cron)->toMatch("#^(\\S+\\s+){5}deploy {$this->vps}/deploy/prune-images\\.sh #m")
            ->and(preg_match("#^(\\S+\\s+){5}deploy {$this->vps}/deploy/backup\\.sh #m", $cron))->toBe($withBackup ? 1 : 0)
            ->and(str_contains($log, 'PENDENTE: cron do backup'))->toBe(! $withBackup);
    })->with([
        'nada configurado' => ['', false],
        'só o bucket' => [$backupBucket, false],
        'só a chave pública' => [$backupKey, false],
        'o bucket sem o nome' => [str_replace("BACKUP_S3_BUCKET=luxclin-db-backup\n", '', $backupBucket).$backupKey, false],
        'bucket e chave pública' => [$backupBucket.$backupKey, true],
    ]);

    it('rodado de novo, põe a linha do backup quando a configuração chega, mantém o arquivo idêntico sem mudança e tira a linha quando a configuração sai', function () use ($cronInSandbox, $installCrons, $backupBucket, $backupKey): void {
        $cronInSandbox->call($this);
        $backupJob = "#^(\\S+\\s+){5}deploy {$this->vps}/deploy/backup\\.sh #m";

        [$pending] = $installCrons->call($this, $backupBucket);
        [$configured] = $installCrons->call($this, $backupBucket.$backupKey);
        [$again] = $installCrons->call($this, $backupBucket.$backupKey);
        [$withdrawn] = $installCrons->call($this, $backupBucket);

        expect($pending)->not->toMatch($backupJob)
            ->and($configured)->toMatch($backupJob)
            ->and($again)->toBe($configured)
            ->and($withdrawn)->not->toMatch($backupJob)
            ->and($withdrawn)->toBe($pending);
    });

    it('grava vm.overcommit_memory = 1 no próprio arquivo do sysctl.d e o aplica, com o mesmo resultado rodado de novo', function (): void {
        $sysctlFile = "{$this->sandbox}/sysctl.d-60-luxclin-overcommit.conf";
        $functions = str_replace('readonly OVERCOMMIT_SYSCTL=/etc/sysctl.d/60-luxclin-overcommit.conf', "readonly OVERCOMMIT_SYSCTL={$sysctlFile}", File::get("{$this->vps}/deploy/bootstrap-funcoes.sh"), $replaced);
        expect($replaced)->toBe(1);
        File::put("{$this->vps}/deploy/bootstrap-funcoes.sh", $functions);

        $run = fn (): ProcessResult => runBootstrapFunctions($this->vps, <<<BASH
            # Dublê do sysctl: registra os argumentos e lê o arquivo pedido no -p; não altera o kernel.
            sysctl() { printf '%s|%s\n' "\$*" "\$(cat "\${@: -1}")" >> {$this->sandbox}/sysctl.log; }
            setup_overcommit
            BASH);

        $first = $run();
        $afterFirst = File::get($sysctlFile);
        $second = $run();

        expect($first->exitCode())->toBe(0, $first->errorOutput())
            ->and($second->exitCode())->toBe(0, $second->errorOutput())
            ->and($afterFirst)->toBe("vm.overcommit_memory = 1\n")
            ->and(File::get($sysctlFile))->toBe($afterFirst)
            ->and(file("{$this->sandbox}/sysctl.log", FILE_IGNORE_NEW_LINES))->toBe(array_fill(0, 2, "-q -p {$sysctlFile}|vm.overcommit_memory = 1"));
    });

    it('chama o setup_overcommit no main do bootstrap', function (): void {
        $result = runBootstrapFunctions($this->vps, 'declare -f main');

        expect($result->exitCode())->toBe(0)
            ->and(array_map('trim', explode("\n", $result->output())))->toContain('setup_overcommit;');
    });
});

describe('scripts de deploy/', function (): void {
    it('nenhum termina um pipe em grep -q, que sob pipefail derruba quem escreve no pipe', function (): void {
        $offending = [];
        foreach (glob(base_path('deploy/*.sh')) as $script) {
            $code = implode("\n", array_filter(
                file($script, FILE_IGNORE_NEW_LINES),
                fn (string $line): bool => ! str_starts_with(ltrim($line), '#'),
            ));
            $joined = preg_replace('/(\\\\|\|)\s*\n\s*/', '$1 ', $code);
            if (preg_match_all('/(?<!\|)\|(?!\|)\s*grep\s[^|;&\n]*?(?<=\s)-[A-Za-z]*q/', $joined, $matches)) {
                $offending[basename($script)] = $matches[0];
            }
        }

        expect(glob(base_path('deploy/*.sh')))->not->toBeEmpty()
            ->and($offending)->toBe([]);
    });

    it('o bootstrap lê o arquivo de configuração como dado, sem source nem eval dele', function (): void {
        $code = implode("\n", array_filter(
            file(base_path('deploy/bootstrap.sh'), FILE_IGNORE_NEW_LINES),
            fn (string $line): bool => ! str_starts_with(ltrim($line), '#'),
        ));

        preg_match_all('/(?:^|[;&|(]|\bthen|\bdo)\s*(?:source|\.)\s+(.+?)\s*$/m', $code, $sourced);

        expect($code)->not->toMatch('/\beval\b/')
            ->and($sourced[1])->toEqualCanonicalizing(['"$(dirname "${BASH_SOURCE[0]}")/lib.sh"', '/etc/os-release']);
    });
});
