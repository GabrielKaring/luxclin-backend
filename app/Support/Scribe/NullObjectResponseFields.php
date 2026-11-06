<?php

declare(strict_types=1);

namespace App\Support\Scribe;

use Knuckles\Camel\Output\OutputEndpointData;
use Knuckles\Scribe\Writing\OpenApiSpecGenerators\OpenApiGenerator;

// O Scribe tipa o campo da resposta pelo exemplo, e o campo que sai null nele vira string: vale o tipo
// declarado no #[ResponseField], também dentro dos itens de lista.
class NullObjectResponseFields extends OpenApiGenerator
{
    private const DECLARABLE_TYPES = ['object', 'number', 'integer', 'boolean', 'array'];

    public function pathItem(array $pathItem, array $groupedEndpoints, OutputEndpointData $endpoint): array
    {
        foreach ($pathItem['responses'] ?? [] as $status => $response) {
            foreach ($response['content'] ?? [] as $contentType => $content) {
                if (isset($content['schema'])) {
                    $pathItem['responses'][$status]['content'][$contentType]['schema'] = $this->typed($content['schema'], $endpoint, '');
                }
            }
        }

        return $pathItem;
    }

    private function typed(array $schema, OutputEndpointData $endpoint, string $path): array
    {
        foreach ($schema['oneOf'] ?? [] as $index => $option) {
            $schema['oneOf'][$index] = $this->typed($option, $endpoint, $path);
        }

        foreach ($schema['properties'] ?? [] as $name => $property) {
            $schema['properties'][$name] = $this->typed($property, $endpoint, ltrim("{$path}.{$name}", '.'));
        }

        if (isset($schema['items'])) {
            $schema['items'] = $this->typed($schema['items'], $endpoint, $path);
        }

        $declared = $endpoint->responseFields[$path]->type ?? null;

        if (array_key_exists('example', $schema) && $schema['example'] === null && in_array($declared, self::DECLARABLE_TYPES, true)) {
            $schema['type'] = $declared;
        }

        return $schema;
    }
}
