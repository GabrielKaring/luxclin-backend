<?php

declare(strict_types=1);

it('tolera reapresentação do refresh token por dez segundos quando nada é configurado', function (): void {
    expect(config('auth.refresh_grace_seconds'))->toBe(10);
});
