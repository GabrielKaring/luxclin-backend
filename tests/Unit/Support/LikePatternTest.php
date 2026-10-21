<?php

declare(strict_types=1);

use App\Support\LikePattern;

it('escape faz de barra invertida, porcentagem e sublinhado texto literal no LIKE, sem escapar duas vezes', function (): void {
    expect(LikePattern::escape('50%_a\\b'))->toBe('50\\%\\_a\\\\b')
        ->and(LikePattern::escape('\\%'))->toBe('\\\\\\%')
        ->and(LikePattern::escape('Maria Souza'))->toBe('Maria Souza');
});

it('contains envolve o fragmento escapado com porcentagem dos dois lados', function (): void {
    expect(LikePattern::contains('a_b'))->toBe('%a\\_b%')
        ->and(LikePattern::contains(''))->toBe('%%');
});
