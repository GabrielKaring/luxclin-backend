<?php

declare(strict_types=1);

use App\Http\Requests\Resource\IndexProcedureRequest;
use Illuminate\Support\Facades\Validator;

describe('Requests do módulo de Procedimentos', function (): void {
    it('IndexProcedureRequest documenta exatamente os filtros que valida', function (): void {
        $request = new IndexProcedureRequest;

        expect(array_keys($request->queryParameters()))
            ->toEqualCanonicalizing(array_keys($request->rules()));
    });

    it('IndexProcedureRequest descreve e exemplifica cada filtro documentado', function (): void {
        foreach ((new IndexProcedureRequest)->queryParameters() as $field => $meta) {
            expect($meta)->toHaveKeys(['description', 'example'], "campo {$field}")
                ->and($meta['description'])->not->toBeEmpty("descrição de {$field}")
                ->and($meta['example'])->not->toBeEmpty("exemplo de {$field}");
        }
    });

    it('IndexProcedureRequest fixa o exemplo de active em true, sem sortear do Rule::in', function (): void {
        $request = new IndexProcedureRequest;

        expect($request->queryParameters()['active']['example'])->toBe('true')
            ->and($request->queryParameters()['search']['example'])->toBe('Limpeza');
    });

    it('os exemplos documentados do IndexProcedureRequest passam nas próprias regras', function (): void {
        $request = new IndexProcedureRequest;

        $payload = array_map(
            static fn (array $meta): mixed => $meta['example'],
            $request->queryParameters(),
        );

        expect(Validator::make($payload, $request->rules())->passes())->toBeTrue();
    });
});
