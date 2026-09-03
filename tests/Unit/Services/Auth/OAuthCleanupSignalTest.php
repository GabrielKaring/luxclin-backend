<?php

declare(strict_types=1);

use App\Services\Auth\OAuthCleanupSignal;
use Illuminate\Support\Facades\Cache;
use Tests\Support\OverlappingCleanupFailureCache;

beforeEach(function (): void {
    $this->signal = new OAuthCleanupSignal;
});

it('preserva o failing_since da primeira falha ao acumular falhas seguintes', function (): void {
    $this->freezeTime();
    $firstFailureAt = now()->toIso8601String();

    $this->signal->recordFailure();

    $this->travel(10)->minutes();
    $this->signal->recordFailure();
    $this->signal->recordFailure();

    $snapshot = $this->signal->snapshot();

    expect($snapshot->consecutiveFailures)->toBe(3)
        ->and($snapshot->failingSince->toIso8601String())->toBe($firstFailureAt);
});

it('zera o contador de falhas ao registrar um sucesso', function (): void {
    $this->signal->recordFailure();
    $this->signal->recordFailure();

    $this->signal->recordSuccess();

    expect($this->signal->snapshot()->consecutiveFailures)->toBe(0);
});

it('não perde incremento quando duas janelas de falha se sobrepõem', function (): void {
    $overlappingSignal = new OAuthCleanupSignal;

    Cache::swap(new OverlappingCleanupFailureCache(
        app('cache'),
        'auth:oauth:cleanup:failures',
        fn () => $overlappingSignal->recordFailure(),
    ));

    $this->signal->recordFailure();

    expect($this->signal->snapshot()->consecutiveFailures)->toBe(2);
});
