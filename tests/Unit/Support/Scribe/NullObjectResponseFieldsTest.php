<?php

declare(strict_types=1);

use App\Support\Scribe\NullObjectResponseFields;
use Knuckles\Camel\Output\OutputEndpointData;
use Knuckles\Scribe\Tools\DocumentationConfig;

/**
 * @param  array<string, mixed>  $schema
 * @return array<string, mixed>
 */
function scribePathItemWith(array $schema): array
{
    return ['responses' => ['200' => ['content' => ['application/json' => ['schema' => $schema]]]]];
}

/**
 * @param  array<string, string>  $declaredTypes
 */
function scribeEndpointDeclaring(array $declaredTypes): OutputEndpointData
{
    $responseFields = [];

    foreach ($declaredTypes as $name => $type) {
        $responseFields[$name] = ['name' => $name, 'type' => $type, 'description' => '', 'required' => false, 'nullable' => true];
    }

    return new OutputEndpointData([
        'httpMethods' => ['GET'],
        'uri' => 'api/v1/exemplo',
        'metadata' => [],
        'responseFields' => $responseFields,
    ]);
}

/**
 * @return array<string, mixed>
 */
function scribeTypedSchema(array $schema, OutputEndpointData $endpoint): array
{
    $generator = new NullObjectResponseFields(new DocumentationConfig([]));

    return $generator->pathItem(scribePathItemWith($schema), [], $endpoint)['responses']['200']['content']['application/json']['schema'];
}

/**
 * @return array<string, mixed>
 */
function scribeListWithNullItemField(string $field): array
{
    return [
        'type' => 'object',
        'properties' => [
            'data' => [
                'type' => 'object',
                'properties' => [
                    'suggestions' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'object',
                            'properties' => [$field => ['type' => 'string', 'example' => null]],
                        ],
                    ],
                ],
            ],
        ],
    ];
}

it('tipa o campo null de item de lista pelo tipo escalar declarado', function (string $declared): void {
    $schema = scribeTypedSchema(scribeListWithNullItemField('lift'), scribeEndpointDeclaring(['data.suggestions.lift' => $declared]));

    expect($schema['properties']['data']['properties']['suggestions']['items']['properties']['lift']['type'])->toBe($declared);
})->with(['number', 'integer', 'boolean']);

it('tipa o campo null dentro de cada opção do oneOf', function (): void {
    $option = ['type' => 'object', 'properties' => ['data' => ['type' => 'object', 'properties' => ['lift' => ['type' => 'string', 'example' => null]]]]];

    $schema = scribeTypedSchema(['oneOf' => [$option, $option]], scribeEndpointDeclaring(['data.lift' => 'number']));

    expect(array_column(array_column(array_column(array_column($schema['oneOf'], 'properties'), 'data'), 'properties'), 'lift'))
        ->each->toHaveKey('type', 'number');
});

it('mantém object no campo null fora de lista declarado como object', function (): void {
    $schema = ['type' => 'object', 'properties' => ['data' => ['type' => 'object', 'properties' => ['plan' => ['type' => 'string', 'example' => null]]]]];

    $schema = scribeTypedSchema($schema, scribeEndpointDeclaring(['data.plan' => 'object']));

    expect($schema['properties']['data']['properties']['plan']['type'])->toBe('object');
});

it('não troca o tipo quando o declarado está fora dos tipos aceitos', function (): void {
    $schema = scribeTypedSchema(scribeListWithNullItemField('lift'), scribeEndpointDeclaring(['data.suggestions.lift' => 'datetime']));

    expect($schema['properties']['data']['properties']['suggestions']['items']['properties']['lift']['type'])->toBe('string');
});

it('não troca o tipo do campo sem ResponseField declarado', function (): void {
    $schema = scribeTypedSchema(scribeListWithNullItemField('lift'), scribeEndpointDeclaring(['data.suggestions.outro' => 'number']));

    expect($schema['properties']['data']['properties']['suggestions']['items']['properties']['lift']['type'])->toBe('string');
});

it('não troca o tipo do campo cujo exemplo não é null', function (): void {
    $schema = ['type' => 'object', 'properties' => ['data' => ['type' => 'object', 'properties' => ['lift' => ['type' => 'string', 'example' => '1.5']]]]];

    $schema = scribeTypedSchema($schema, scribeEndpointDeclaring(['data.lift' => 'number']));

    expect($schema['properties']['data']['properties']['lift']['type'])->toBe('string');
});
