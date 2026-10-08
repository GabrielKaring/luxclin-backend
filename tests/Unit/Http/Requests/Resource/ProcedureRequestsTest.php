<?php

declare(strict_types=1);

use App\Http\Requests\Resource\IndexProcedureRequest;
use Illuminate\Support\Facades\Validator;

describe('Requests do módulo de Procedimentos', function (): void {
    it('IndexProcedureRequest documenta exatamente os filtros que valida, com exemplo fixo que passa nas próprias regras', function (): void {
        $request = new IndexProcedureRequest;
        $documented = $request->queryParameters();

        expect(array_keys($documented))->toEqualCanonicalizing(array_keys($request->rules()));

        foreach ($documented as $field => $meta) {
            expect($meta)->toHaveKeys(['description', 'example'], "campo {$field}")
                ->and($meta['description'])->not->toBeEmpty("descrição de {$field}")
                ->and($meta['example'])->not->toBeEmpty("exemplo de {$field}");
        }

        expect($documented['active']['example'])->toBe('true')
            ->and($documented['search']['example'])->toBe('Limpeza');

        $payload = array_map(static fn (array $meta): mixed => $meta['example'], $documented);

        expect(Validator::make($payload, $request->rules())->passes())->toBeTrue();
    });
});
