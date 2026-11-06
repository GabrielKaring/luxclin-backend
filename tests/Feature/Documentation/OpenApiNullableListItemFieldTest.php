<?php

declare(strict_types=1);

use Symfony\Component\Yaml\Yaml;

describe('campo escalar anulável dentro dos itens de uma lista na spec versionada', function (): void {
    it('documenta o lift das sugestões como number anulável nos dois exemplos do próximo procedimento, inclusive no que sai null', function (): void {
        $spec = Yaml::parseFile(base_path('docs/api/openapi.yaml'));
        $variants = $spec['paths']['/api/v1/analytics/next-procedure/clients/{client_id}']['get']['responses'][200]['content']['application/json']['schema']['oneOf'];

        $liftSchemas = array_map(
            fn (array $variant): array => $variant['properties']['data']['properties']['suggestions']['items']['properties']['lift'],
            $variants,
        );

        expect($liftSchemas)->toHaveCount(2)
            ->and(array_column($liftSchemas, 'example'))->toContain(null);

        foreach ($liftSchemas as $lift) {
            expect($lift)->toMatchArray(['type' => 'number', 'nullable' => true]);
        }
    });
});
