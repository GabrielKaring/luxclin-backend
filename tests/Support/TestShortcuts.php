<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * Atalhos de velocidade da suíte, desligáveis por `TEST_SHORTCUTS_OFF` (lista separada por vírgula, ou `all`):
 * `seed` volta a semear o catálogo a cada teste, `boot` deixa de reaproveitar config e rotas, `truncation` volta
 * a truncar tabela por tabela e `roles` volta a dar à clínica da factory os papéis pelo caminho real.
 */
final class TestShortcuts
{
    public static function enabled(string $name): bool
    {
        $disabled = array_map('trim', explode(',', (string) getenv('TEST_SHORTCUTS_OFF')));

        return ! in_array('all', $disabled, true) && ! in_array($name, $disabled, true);
    }
}
