<?php

declare(strict_types=1);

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

function ciJobRunningConfiguration(string $configuration): array
{
    $jobs = array_filter(
        ciWorkflow()['jobs'],
        fn (array $job): bool => str_contains(ciJobScript($job), "--configuration={$configuration}"),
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

test('o check obrigatório Tests + Coverage roda a suíte com piso de 75% e publica a cobertura do Sonar', function () {
    [, $job] = ciJobByName('Tests + Coverage');

    expect(ciJobScript($job))->toContain('--coverage')->toContain('--min=75')
        ->and(ciJobArtifacts($job, 'actions/upload-artifact'))->toContain('coverage-report');
});

test('o recorte de :dataset roda com a própria configuração, piso de 90% e publica o artifact', function (string $configuration, string $artifact) {
    [, $job] = ciJobRunningConfiguration($configuration);

    expect(ciJobScript($job))->toContain('--coverage')->toContain('--min=90')
        ->and(ciJobArtifacts($job, 'actions/upload-artifact'))->toBe([$artifact]);
})->with([
    'agendamento' => ['phpunit.appointment.xml', 'coverage-report-appointment'],
    'financeiro' => ['phpunit.financial.xml', 'coverage-report-financial'],
]);

test('a suíte e os recortes rodam em paralelo, sem dependência entre si, e pulam PR em rascunho', function () {
    $jobs = [
        ciJobByName('Tests + Coverage'),
        ciJobRunningConfiguration('phpunit.appointment.xml'),
        ciJobRunningConfiguration('phpunit.financial.xml'),
    ];
    $keys = array_column($jobs, 0);

    foreach ($jobs as [$key, $job]) {
        expect(array_intersect(ciJobNeeds($job), $keys))->toBe([], "{$key} depende de outro job de teste")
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
