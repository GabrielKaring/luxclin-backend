<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Configuração do Pest PHP - Luxclin
|--------------------------------------------------------------------------
|
| Aqui definimos o TestCase base para cada suite de testes.
| Todos os testes de Feature e Unit herdam as configurações desta instância.
|
*/

uses(Tests\TestCase::class)->in('Feature', 'Unit');
