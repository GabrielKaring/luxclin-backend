<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Symfony\Component\Yaml\Yaml;

/**
 * @return array<string, mixed>
 */
function openApiSpec(): array
{
    return Yaml::parseFile(base_path('docs/api/openapi.yaml'));
}

function normalizedApiPath(string $path): string
{
    $withoutLeadingSlash = ltrim($path, '/');

    return (string) preg_replace('/\{[^}]+\}/', '{param}', $withoutLeadingSlash);
}

/**
 * @return list<string>
 */
function normalizedRegisteredApiPaths(): array
{
    $paths = [];

    foreach (Route::getRoutes() as $route) {
        $uri = $route->uri();

        if (str_starts_with($uri, 'api/') && ! str_starts_with($uri, 'api/internal/')) {
            $paths[] = normalizedApiPath($uri);
        }
    }

    return array_values(array_unique($paths));
}

/**
 * @return list<string>
 */
function normalizedSpecPaths(): array
{
    return array_values(array_unique(array_map(normalizedApiPath(...), array_keys(openApiSpec()['paths']))));
}

const OPEN_API_SPEC_TEST_HTTP_METHODS = ['get', 'post', 'put', 'patch', 'delete', 'options', 'head', 'trace'];

/**
 * @return list<array<string, mixed>>
 */
function specOperations(): array
{
    $operations = [];

    foreach (openApiSpec()['paths'] as $pathItem) {
        foreach ($pathItem as $key => $operation) {
            if (in_array($key, OPEN_API_SPEC_TEST_HTTP_METHODS, true)) {
                $operations[] = $operation;
            }
        }
    }

    return $operations;
}

/**
 * @return list<string>
 */
function specOperationIds(): array
{
    return array_column(specOperations(), 'operationId');
}

describe('vazamento de detalhes internos na spec versionada', function (): void {
    it('não expõe stack trace, SQL ou caminho de servidor na spec publicada', function (): void {
        $raw = file_get_contents(base_path('docs/api/openapi.yaml'));

        foreach (['trace', 'exception', 'SQLSTATE', 'QueryException', '/var/www/html'] as $needle) {
            expect(str_contains($raw, $needle))->toBeFalse(
                "A spec contém \"{$needle}\", sinal de resposta obtida por chamada viva.",
            );
        }
    });
});

describe('cobertura das rotas da API pela spec', function (): void {
    it('documenta o mesmo número de paths que a aplicação registra sob api/*', function (): void {
        expect(normalizedSpecPaths())->toHaveCount(count(normalizedRegisteredApiPaths()));
    });

    it('documenta cada rota registrada sob api/*', function (): void {
        $faltando = array_values(array_diff(normalizedRegisteredApiPaths(), normalizedSpecPaths()));

        expect($faltando)->toBe([]);
    });

    it('documenta o path estático de listagem de procedimentos', function (): void {
        expect(openApiSpec()['paths'])->toHaveKey('/api/v1/procedures');
    });
});

describe('unicidade do operationId na spec versionada', function (): void {
    it('atribui operationId a todas as operações documentadas', function (): void {
        expect(specOperationIds())->toHaveCount(count(specOperations()));
    });

    it('não repete operationId entre operações documentadas', function (): void {
        $operationIds = specOperationIds();

        $duplicados = array_keys(array_filter(array_count_values($operationIds), fn (int $ocorrencias): bool => $ocorrencias > 1));

        expect($duplicados)->toBe([]);
    });
});

describe('filtro de listagem de procedimentos documentado como query', function (): void {
    it('documenta search e active como parâmetros de query, sem requestBody no GET', function (): void {
        $get = openApiSpec()['paths']['/api/v1/procedures']['get'];

        $parameterNames = array_column($get['parameters'], 'name');
        $parametersByName = array_column($get['parameters'], null, 'name');

        expect($parameterNames)->toContain('search', 'active')
            ->and($parametersByName['search']['in'])->toBe('query')
            ->and($parametersByName['active']['in'])->toBe('query')
            ->and($parametersByName['search']['example'])->toBe('Limpeza')
            ->and($parametersByName['active']['example'])->toBe('true')
            ->and($get)->not->toHaveKey('requestBody');
    });
});

describe('respostas documentadas das rotas autorizadas por permissão', function (): void {
    it('documenta os status que a rota devolve', function (string $path, string $method, array $statuses): void {
        $documented = array_map(intval(...), array_keys(openApiSpec()['paths'][$path][$method]['responses']));

        expect($documented)->toEqualCanonicalizing($statuses);
    })->with([
        'leitura da matriz' => ['/api/v1/settings/permissions', 'get', [200, 403]],
        'troca de permissões do papel' => ['/api/v1/settings/permissions/{role}', 'put', [200, 403, 404, 422]],
        'listagem de clientes' => ['/api/v1/clients', 'get', [200, 403]],
    ]);
});
