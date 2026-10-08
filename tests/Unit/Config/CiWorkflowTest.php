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
            'scripts/ci/coverage.php check coverage.xml --min=75',
            'scripts/ci/coverage.php check coverage.xml --min=90 --source=phpunit.appointment.xml',
            'scripts/ci/coverage.php check coverage.xml --min=90 --source=phpunit.financial.xml',
        ]);
})->with([
    'todos acima do piso' => ['', 0],
    'global abaixo de 75%' => ['--min=75', 1],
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

test('as quatro fatias da matriz consomem o plano único gerado pelo job de plano', function () {
    [$planKey, $plan] = ciJobRunning('shard.php plan');
    [, $shard] = ciJobRunning('shard.php config');

    expect(ciJobScript($plan))->toContain('--shards=4')
        ->and(ciJobArtifacts($plan, 'actions/upload-artifact'))->toBe(['test-plan'])
        ->and(ciJobNeeds($shard))->toBe([$planKey])
        ->and($shard['strategy']['matrix']['shard'])->toBe([1, 2, 3, 4])
        ->and(ciJobArtifacts($shard, 'actions/download-artifact'))->toBe(['test-plan'])
        ->and(ciJobScript($shard))->toContain('--shard=${{ matrix.shard }}');
});

test('pesos e mapa de testes afetados só são gerados no push da develop e vão para o cache, nunca para artifact, e o XML de cobertura não é gerado', function () {
    [, $job] = ciJobByName('Tests + Coverage');

    $developOnly = array_values(array_filter($job['steps'], fn (array $step): bool => str_contains($step['run'] ?? '', 'shard.php weights')
        || str_contains($step['run'] ?? '', 'affected.php map')
        || str_starts_with($step['uses'] ?? '', 'actions/cache/save')));
    $cacheKeys = array_values(array_filter(array_map(fn (array $step): ?string => $step['with']['key'] ?? null, $developOnly)));
    $uploadedPaths = implode("\n", array_map(
        fn (array $step): string => $step['with']['path'] ?? '',
        array_filter($job['steps'], fn (array $step): bool => str_starts_with($step['uses'] ?? '', 'actions/upload-artifact')),
    ));

    expect($developOnly)->toHaveCount(4)
        ->and(array_map(fn (array $step): ?string => $step['if'] ?? null, $developOnly))
        ->each->toBe("github.event_name == 'push' && github.ref == 'refs/heads/develop'")
        ->and($cacheKeys)->toEqualCanonicalizing(['test-weights-${{ github.sha }}', 'affected-map-${{ github.sha }}'])
        ->and($uploadedPaths)->not->toContain('affected-map')->not->toContain('test-weights')
        ->and(ciJobScript($job))->not->toContain('--xml')
        ->and(ciJobArtifacts($job, 'actions/upload-artifact'))->not->toContain('coverage-xml');
});

test('o Affected tests roda só em PR fora de rascunho, com o mapa restaurado do cache, e executa a seleção com pest sem cobertura', function () {
    [, $job] = ciJobByName('Affected tests');

    $restored = array_values(array_filter($job['steps'], fn (array $step): bool => str_starts_with($step['uses'] ?? '', 'actions/cache/restore')));
    $pest = array_values(array_filter(array_column($job['steps'], 'run'), fn (string $run): bool => str_contains($run, 'pest')));

    expect($job['if'])->toContain("github.event_name == 'pull_request'")->toContain(CI_DRAFT_GUARD)
        ->and(ciJobNeeds($job))->toBe([])
        ->and($restored)->toHaveCount(1)
        ->and($restored[0]['with']['restore-keys'])->toBe('affected-map-')
        ->and(ciJobScript($job))->toContain('affected.php select --map='.$restored[0]['with']['path'])
        ->and($pest)->toHaveCount(1)
        ->and($pest[0])->toContain('--configuration=phpunit.affected.xml')->not->toContain('--coverage');
});

test('o Affected tests lista os alterados pelo diff do merge commit do PR contra o primeiro pai, sem renomeação, e não pelo base.sha', function () {
    [, $job] = ciJobByName('Affected tests');

    $listing = array_values(array_filter($job['steps'], fn (array $step): bool => str_contains($step['run'] ?? '', 'git diff')));

    expect($listing)->toHaveCount(1)
        ->and($listing[0]['run'])->toContain('git diff --name-only --no-renames HEAD^1 HEAD > coverage/changed-files.txt')
        ->and(json_encode($listing[0]))->not->toContain('base.sha')->not->toContain('BASE_SHA');
});

test('nenhum job depende do Affected tests, que não é gate do check obrigatório', function () {
    [$affectedKey] = ciJobByName('Affected tests');

    foreach (ciWorkflow()['jobs'] as $key => $job) {
        expect(in_array($affectedKey, ciJobNeeds($job), true))->toBeFalse("{$key} depende do Affected tests");
    }
});

test('plano e fatias pulam PR em rascunho, e só as fatias dependem do plano', function () {
    $jobs = [
        ciJobRunning('shard.php plan'),
        ciJobRunning('shard.php config'),
    ];
    $keys = array_column($jobs, 0);
    $allowed = [$keys[1] => [$keys[0]]];

    foreach ($jobs as [$key, $job]) {
        expect(array_values(array_intersect(ciJobNeeds($job), $keys)))->toBe($allowed[$key] ?? [], "{$key} depende de outro job de teste")
            ->and($job['if'] ?? '')->toContain(CI_DRAFT_GUARD);
    }
});

test('o Sonar espera o check Tests + Coverage e baixa a cobertura dele', function () {
    [$testKey] = ciJobByName('Tests + Coverage');
    [, $sonar] = ciJobByName('SonarCloud Analysis');

    expect(ciJobNeeds($sonar))->toContain($testKey)
        ->and(ciJobArtifacts($sonar, 'actions/download-artifact'))->toBe(['coverage-report']);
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
