<?php

declare(strict_types=1);
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Configuração do Pest PHP - Luxclin
|--------------------------------------------------------------------------
|
| Aqui definimos o TestCase base para cada suite de testes.
| Todos os testes de Feature e Unit herdam as configurações desta instância.
|
*/

uses(TestCase::class)->in('Feature', 'Unit');

/**
 * Payload mínimo válido de procedimento, com os campos extras mesclados.
 *
 * @param  array<string, mixed>  $extra
 * @return array<string, mixed>
 */
function procedurePayload(array $extra = []): array
{
    return array_merge([
        'name' => 'Limpeza de Pele',
        'duration_minutes' => 60,
        'price' => 150.00,
        'commission_type' => 'percentage',
        'commission_value' => 20,
    ], $extra);
}
