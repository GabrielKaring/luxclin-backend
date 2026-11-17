<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Process;
use Symfony\Component\Yaml\Yaml;

function ciWorkflow(): array
{
    return Yaml::parseFile(base_path('.github/workflows/ci.yml'));
}

function ciJobByName(string $name): array
{
    $jobs = array_filter(ciWorkflow()['jobs'], fn (array $job): bool => ($job['name'] ?? null) === $name);

    expect($jobs)->toHaveCount(1);

    return [array_key_first($jobs), reset($jobs)];
}

function ciJobRunning(string $command): array
{
    $jobs = array_filter(
        ciWorkflow()['jobs'],
        fn (array $job): bool => str_contains(ciJobScript($job), $command),
    );

    expect($jobs)->toHaveCount(1);

    return [array_key_first($jobs), reset($jobs)];
}

function ciJobScript(array $job): string
{
    return implode("\n", array_column($job['steps'] ?? [], 'run'));
}

function ciJobArtifacts(array $job, string $action): array
{
    $steps = array_filter(
        $job['steps'] ?? [],
        fn (array $step): bool => str_starts_with($step['uses'] ?? '', $action),
    );

    return array_map(fn (array $step): string => $step['with']['name'], array_values($steps));
}

function ciJobNeeds(array $job): array
{
    return (array) ($job['needs'] ?? []);
}

const CI_DRAFT_GUARD = 'github.event.pull_request.draft != true';

test('o check obrigatório Tests + Coverage junta a cobertura das fatias e publica o clover do Sonar', function () {
    [, $job] = ciJobByName('Tests + Coverage');

    expect(ciJobScript($job))->toContain('phpcov merge --clover coverage.xml coverage')
        ->and(ciJobArtifacts($job, 'actions/upload-artifact'))->toContain('coverage-report');
});

test('o Tests + Coverage aplica os três pisos sobre o clover juntado e reprova sem parar no primeiro: :dataset', function (string $failing, int $exitCode) {
    [, $job] = ciJobByName('Tests + Coverage');

    $steps = array_values(array_filter($job['steps'], fn (array $step): bool => str_contains($step['run'] ?? '', 'coverage.php check')));
    $bin = sys_get_temp_dir().'/ci-fake-php-'.bin2hex(random_bytes(6));
    $log = "{$bin}/calls.log";
    mkdir($bin);
    file_put_contents("{$bin}/php", "#!/bin/sh\necho \"\$*\" >> \"\$CALLS\"\ncase \"\$*\" in *\"\$FAILING\"*) [ -n \"\$FAILING\" ] && exit 1;; esac\nexit 0\n");
    chmod("{$bin}/php", 0755);

    $result = Process::env(['PATH' => $bin.':'.getenv('PATH'), 'CALLS' => $log, 'FAILING' => $failing])
        ->run(['bash', '--noprofile', '--norc', '-eo', 'pipefail', '-c', $steps[0]['run']]);
    $calls = file($log, FILE_IGNORE_NEW_LINES);

    array_map('unlink', glob("{$bin}/*"));
    rmdir($bin);

    expect($steps)->toHaveCount(1)
        ->and($result->exitCode())->toBe($exitCode)
        ->and($calls)->toBe([
            'scripts/ci/coverage.php check coverage.xml --min=80',
            'scripts/ci/coverage.php check coverage.xml --min=90 --source=phpunit.appointment.xml',
            'scripts/ci/coverage.php check coverage.xml --min=90 --source=phpunit.financial.xml',
        ]);
})->with([
    'todos acima do piso' => ['', 0],
    'global abaixo de 80%' => ['--min=80', 1],
    'agendamento abaixo de 90%' => ['phpunit.appointment.xml', 1],
    'financeiro abaixo de 90%' => ['phpunit.financial.xml', 1],
]);

test('o Tests + Coverage espera só as fatias, roda sempre e reprova se alguma não passou', function () {
    [, $job] = ciJobByName('Tests + Coverage');
    [$shardKey] = ciJobRunning('shard.php config');

    $gate = array_values(array_filter(
        $job['steps'],
        fn (array $step): bool => ($step['env']['NEEDS'] ?? null) === '${{ toJSON(needs) }}',
    ));

    expect(ciJobNeeds($job))->toBe([$shardKey])
        ->and($job['if'])->toStartWith('always() && ')->toContain(CI_DRAFT_GUARD)
        ->and($gate)->toHaveCount(1)
        ->and($gate[0])->not->toHaveKey('if')
        ->and($gate[0]['run'])->toContain('.result != "success"')->toContain('exit 1');
});

test('nenhum job roda a suíte de um recorte à parte: os pisos dos recortes saem do clover juntado', function (string $configuration) {
    $running = array_keys(array_filter(
        ciWorkflow()['jobs'],
        fn (array $job): bool => str_contains(ciJobScript($job), "--configuration={$configuration}"),
    ));

    expect($running)->toBe([]);
})->with(['phpunit.appointment.xml', 'phpunit.financial.xml']);

test('a fatia monta o próprio plano com os pesos restaurados do cache, sem depender de outro job nem rodar em rascunho', function () {
    [$planKey, $shard] = ciJobRunning('shard.php plan');
    [$configKey] = ciJobRunning('shard.php config');

    $steps = array_values($shard['steps']);
    $restoreAt = array_key_first(array_filter($steps, fn (array $step): bool => str_starts_with($step['uses'] ?? '', 'actions/cache/restore')));
    $planAt = array_key_first(array_filter($steps, fn (array $step): bool => str_contains($step['run'] ?? '', 'shard.php plan')));

    expect($planKey)->toBe($configKey)
        ->and(ciJobNeeds($shard))->toBe([])
        ->and($shard['if'] ?? '')->toContain(CI_DRAFT_GUARD)
        ->and($shard['strategy']['matrix']['shard'])->toBe([1])
        ->and(ciJobScript($shard))->toContain('--shards=1')->toContain('--shard=${{ matrix.shard }}')
        ->and($restoreAt)->not->toBeNull()->toBeLessThan($planAt)
        ->and($steps[$restoreAt]['with']['restore-keys'])->toBe('test-weights-')
        ->and($steps[$planAt]['run'])->toContain('--weights='.$steps[$restoreAt]['with']['path'])
        ->and(ciJobArtifacts($shard, 'actions/download-artifact'))->toBe([]);
});

test('o Tests + Coverage verifica nos logs baixados das fatias que cada arquivo rodou uma vez, antes de juntar a cobertura', function () {
    [, $job] = ciJobByName('Tests + Coverage');

    $steps = array_values($job['steps']);
    $downloadAt = array_key_first(array_filter($steps, fn (array $step): bool => str_starts_with($step['uses'] ?? '', 'actions/download-artifact')));
    $verify = array_filter($steps, fn (array $step): bool => str_contains($step['run'] ?? '', 'shard.php verify'));
    $mergeAt = array_key_first(array_filter($steps, fn (array $step): bool => str_contains($step['run'] ?? '', 'phpcov merge')));

    expect($verify)->toHaveCount(1)
        ->and(reset($verify)['run'])->toContain('--configuration=phpunit.xml')->toContain('coverage/shard-*.teamcity')
        ->and(reset($verify))->not->toHaveKey('if')->not->toHaveKey('continue-on-error')
        ->and($downloadAt)->toBeLessThan(array_key_first($verify))
        ->and(array_key_first($verify))->toBeLessThan($mergeAt);
});

test('pesos só são gerados no push da develop e vão para o cache, nunca para artifact, e o XML de cobertura não é gerado', function () {
    [, $job] = ciJobByName('Tests + Coverage');

    $developOnly = array_values(array_filter($job['steps'], fn (array $step): bool => str_contains($step['run'] ?? '', 'shard.php weights')
        || str_starts_with($step['uses'] ?? '', 'actions/cache/save')));
    $cacheKeys = array_values(array_filter(array_map(fn (array $step): ?string => $step['with']['key'] ?? null, $developOnly)));
    $uploadedPaths = implode("\n", array_map(
        fn (array $step): string => $step['with']['path'] ?? '',
        array_filter($job['steps'], fn (array $step): bool => str_starts_with($step['uses'] ?? '', 'actions/upload-artifact')),
    ));

    expect($developOnly)->toHaveCount(2)
        ->and(array_map(fn (array $step): ?string => $step['if'] ?? null, $developOnly))
        ->each->toBe("github.event_name == 'push' && github.ref == 'refs/heads/develop'")
        ->and($cacheKeys)->toBe(['test-weights-${{ github.sha }}'])
        ->and($uploadedPaths)->not->toContain('test-weights')
        ->and(ciJobScript($job))->not->toContain('--xml')
        ->and(ciJobArtifacts($job, 'actions/upload-artifact'))->not->toContain('coverage-xml');
});

test('não há job de testes afetados nem de plano separado das fatias', function () {
    $names = array_column(ciWorkflow()['jobs'], 'name');
    $scripts = implode("\n", array_map('ciJobScript', ciWorkflow()['jobs']));

    expect($names)->not->toContain('Affected tests')->not->toContain('Tests: plan')
        ->and($scripts)->not->toContain('affected.php');
});

test('o Sonar espera o check Tests + Coverage e baixa a cobertura dele', function () {
    [$testKey] = ciJobByName('Tests + Coverage');
    [, $sonar] = ciJobByName('SonarCloud Analysis');

    expect(ciJobNeeds($sonar))->toContain($testKey)
        ->and(ciJobArtifacts($sonar, 'actions/download-artifact'))->toBe(['coverage-report']);
});

test('o Sonar roda só em pull request não draft para a main, nunca para a develop nem no release vindo da develop', function () {
    [, $sonar] = ciJobByName('SonarCloud Analysis');

    expect($sonar['if'] ?? '')->toContain("github.event_name == 'pull_request'")
        ->toContain(CI_DRAFT_GUARD)
        ->toContain("github.base_ref == 'main'")
        ->toContain("github.head_ref != 'develop'")
        ->not->toMatch('/base_ref[^&|]*develop|develop[^&|]*base_ref/');
});

test('push novo cancela só a rodada anterior do mesmo pull request, nunca a de develop ou main', function () {
    $concurrency = ciWorkflow()['concurrency'];

    expect($concurrency['group'])->toContain('github.event.pull_request.number')
        ->and($concurrency['cancel-in-progress'])->toBe("\${{ github.event_name == 'pull_request' }}");
});

test('fora de pull request cada rodada tem grupo próprio, sem enfileirar nem descartar push em develop ou main', function () {
    preg_match('/github\.event\.pull_request\.number\s*\|\|\s*([\w.]+)/', ciWorkflow()['concurrency']['group'], $fallback);

    expect($fallback[1] ?? null)->toBe('github.run_id');
});

function ciStepIndex(array $steps, callable $matches): ?int
{
    return array_key_first(array_filter($steps, $matches));
}

function ciStepRunning(array $steps, string $command): ?int
{
    return ciStepIndex($steps, fn (array $step): bool => str_contains($step['run'] ?? '', $command));
}

test('estilo e spec da API rodam num único job Lint (Pint), sem job docs à parte', function () {
    [$lintKey] = ciJobByName('Lint (Pint)');
    [$specKey] = ciJobRunning('scribe:generate');

    expect(ciWorkflow()['jobs'])->not->toHaveKey('docs')
        ->and($specKey)->toBe($lintKey);
});

test('o Lint verifica o estilo sem corrigir, com o cache do Pint restaurado antes e chaveado pelo composer.lock', function () {
    [, $job] = ciJobByName('Lint (Pint)');

    $steps = array_values($job['steps']);
    $pintAt = ciStepRunning($steps, 'vendor/bin/pint');
    preg_match('/--cache-file=(\S+)/', $steps[$pintAt]['run'] ?? '', $cacheFile);
    $cacheAt = ciStepIndex($steps, fn (array $step): bool => str_starts_with($step['uses'] ?? '', 'actions/cache')
        && ($step['with']['path'] ?? null) === ($cacheFile[1] ?? false));

    expect($steps[$pintAt]['run'])->toContain('--test')
        ->and($cacheAt)->not->toBeNull()->toBeLessThan($pintAt)
        ->and($steps[$cacheAt]['with']['key'])->toContain("hashFiles('composer.lock')")
        ->and($steps[$cacheAt]['with']['restore-keys'])->toContain("hashFiles('composer.lock')");
});

test('a spec é gerada, conferida contra a versionada e validada mesmo com o Pint reprovado, desde que o install tenha passado', function () {
    [, $job] = ciJobByName('Lint (Pint)');

    $steps = array_values($job['steps']);
    $install = $steps[ciStepRunning($steps, 'composer install')];
    $scribe = $steps[ciStepRunning($steps, 'scribe:generate')];
    $dependents = [
        $steps[ciStepRunning($steps, 'git diff --quiet -- docs/api/openapi.yaml')],
        $steps[ciStepRunning($steps, '@redocly/cli')],
    ];
    $upload = $steps[ciStepIndex($steps, fn (array $step): bool => ($step['with']['name'] ?? null) === 'api-docs')];

    expect($install['id'] ?? null)->not->toBeNull()
        ->and($scribe['if'] ?? '')->toContain('!cancelled()')->toContain("steps.{$install['id']}.outcome == 'success'")
        ->and($scribe['id'] ?? null)->not->toBeNull()
        ->and($upload['if'] ?? null)->toBe('always()');

    foreach ($dependents as $step) {
        expect($step['if'] ?? '')->toContain('!cancelled()')->toContain("steps.{$scribe['id']}.outcome == 'success'");
    }
});

test('o Lint audita as dependências de produção pelo composer.lock e reprova só em alerta high ou critical', function () {
    [, $job] = ciJobByName('Lint (Pint)');

    $audits = array_values(array_filter($job['steps'], fn (array $step): bool => str_contains($step['run'] ?? '', 'composer audit')));
    preg_match_all('/--ignore-severity[= ](\S+)/', $audits[0]['run'] ?? '', $ignored);

    expect($audits)->toHaveCount(1)
        ->and($audits[0]['run'])->toContain('--no-dev')->toContain('--locked')
        ->and($ignored[1])->toEqualCanonicalizing(['low', 'medium']);
});

test('nenhum passo do Lint tem continue-on-error, então qualquer falha reprova o job', function () {
    [, $job] = ciJobByName('Lint (Pint)');

    expect(array_filter($job['steps'], fn (array $step): bool => array_key_exists('continue-on-error', $step)))->toBe([]);
});

function ciPostgresDockerArguments(string $script): array
{
    $bin = sys_get_temp_dir().'/ci-fake-docker-'.bin2hex(random_bytes(6));
    mkdir($bin);
    file_put_contents("{$bin}/docker", "#!/bin/sh\nprintf '%s\\n' \"\$@\" > \"\$CALLS\"\n");
    chmod("{$bin}/docker", 0755);

    $result = Process::env(['PATH' => $bin.':'.getenv('PATH'), 'CALLS' => "{$bin}/calls.log", 'RUNNER_TEMP' => $bin])
        ->run(['bash', '--noprofile', '--norc', '-eo', 'pipefail', '-c', $script."\nwait"]);
    $arguments = file("{$bin}/calls.log", FILE_IGNORE_NEW_LINES);

    array_map('unlink', glob("{$bin}/*"));
    rmdir($bin);

    expect($result->exitCode())->toBe(0, $result->errorOutput());

    return $arguments;
}

test('a fatia sobe o Postgres em background por docker run, em tmpfs, sem durabilidade e com as credenciais do job, antes do setup-backend', function () {
    [, $shard] = ciJobRunning('shard.php config');

    $steps = array_values($shard['steps']);
    $setupAt = ciStepIndex($steps, fn (array $step): bool => ($step['uses'] ?? null) === './.github/actions/setup-backend');
    $arguments = ciPostgresDockerArguments($steps[0]['run'] ?? '');
    $imageAt = array_search('postgres:17', $arguments, true);
    $dockerOptions = implode(' ', array_slice($arguments, 0, $imageAt));
    $env = $shard['env'];

    expect($shard)->not->toHaveKey('services')
        ->and(rtrim($steps[0]['run']))->toEndWith('&')
        ->and($setupAt)->not->toBeNull()->toBeGreaterThan(0)
        ->and(array_slice($arguments, 0, 2))->toBe(['run', '-d'])
        ->and($dockerOptions)
        ->toContain('--tmpfs /var/lib/postgresql/data')
        ->toContain("-p {$env['DB_PORT']}:5432")
        ->toContain("-e POSTGRES_DB={$env['DB_DATABASE']}")
        ->toContain("-e POSTGRES_USER={$env['DB_USERNAME']}")
        ->toContain("-e POSTGRES_PASSWORD={$env['DB_PASSWORD']}")
        ->toContain('--name '.$steps[$setupAt]['with']['postgres-container'])
        ->and(array_slice($arguments, $imageAt + 1))->toEqualCanonicalizing([
            '-c', 'fsync=off',
            '-c', 'synchronous_commit=off',
            '-c', 'full_page_writes=off',
            '-c', 'max_locks_per_transaction=256',
        ]);
});

test('o setup-backend espera o Postgres do container informado responder antes de migrar', function () {
    $action = Yaml::parseFile(base_path('.github/actions/setup-backend/action.yml'));

    $steps = array_values($action['runs']['steps']);
    $waitAt = ciStepRunning($steps, 'pg_isready');
    $migrateAt = ciStepRunning($steps, 'migrate');

    expect($action['inputs']['postgres-container']['required'] ?? false)->toBeTrue()
        ->and($waitAt)->not->toBeNull()->toBeLessThan($migrateAt)
        ->and(json_encode($steps[$waitAt], JSON_UNESCAPED_SLASHES))->toContain('${{ inputs.postgres-container }}');
});

test('a fatia publica no resumo os 30 arquivos mais lentos do log TeamCity dos testes, também quando os testes reprovam', function () {
    [, $shard] = ciJobRunning('shard.php config');

    $steps = array_values($shard['steps']);
    $testsAt = ciStepIndex($steps, fn (array $step): bool => ($step['id'] ?? null) === 'tests');
    $slowestAt = ciStepRunning($steps, 'shard.php slowest');
    preg_match('/--log-teamcity=(\S+)/', $steps[$testsAt]['run'] ?? '', $teamcity);

    expect($testsAt)->not->toBeNull()
        ->and($slowestAt)->not->toBeNull()->toBeGreaterThan($testsAt)
        ->and($steps[$slowestAt]['if'] ?? '')->toContain('!cancelled()')->toContain("steps.tests.outcome != 'skipped'")
        ->and($steps[$slowestAt]['run'])
        ->toContain('--top=30')
        ->toContain(' '.$teamcity[1])
        ->toEndWith('>> "$GITHUB_STEP_SUMMARY"');
});

test('fixa toda action externa do CI pelo SHA de 40 hex do commit, com a tag em comentário: :dataset', function (string $file) {
    preg_match_all('/^\s*(?:-\s*)?uses:\s*(.+?)\s*$/m', file_get_contents(base_path($file)), $matches);
    $external = array_values(array_filter($matches[1], fn (string $uses): bool => ! str_starts_with($uses, './')));

    expect($external)->not->toBeEmpty()
        ->each->toMatch('/^[\w.-]+\/[\w.\/-]+@[0-9a-f]{40}\s+#\s*v\d[\w.-]*$/');
})->with(['.github/workflows/ci.yml', '.github/actions/setup-backend/action.yml']);
