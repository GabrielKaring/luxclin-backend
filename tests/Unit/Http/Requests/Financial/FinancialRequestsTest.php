<?php

declare(strict_types=1);

use App\Http\Requests\Financial\CloseCommissionRequest;
use App\Http\Requests\Financial\IndexCommissionRequest;
use App\Http\Requests\Financial\SummaryCommissionRequest;
use App\Rules\ValidPeriod;
use Illuminate\Support\Facades\Validator;

describe('Requests do módulo Financeiro', function (): void {
    it('valida período e profissional como filtros opcionais na listagem e no resumo', function (string $class): void {
        $rules = (new $class)->rules();

        expect(array_keys($rules))->toBe(['period', 'professional_id'])
            ->and($rules['period'][0])->toBe('nullable')
            ->and($rules['period'][1])->toBeInstanceOf(ValidPeriod::class)
            ->and($rules['professional_id'])->toBe(['nullable', 'uuid']);
    })->with([
        'extrato' => [IndexCommissionRequest::class],
        'resumo' => [SummaryCommissionRequest::class],
    ]);

    it('CloseCommissionRequest exige o período de competência', function (): void {
        $rules = (new CloseCommissionRequest)->rules();

        expect(array_keys($rules))->toBe(['period'])
            ->and($rules['period'][0])->toBe('required')
            ->and($rules['period'][1])->toBeInstanceOf(ValidPeriod::class);
    });

    it('documenta exatamente os campos que valida, cada um descrito e com exemplo que passa nas próprias regras', function (string $class, string $method): void {
        $request = new $class;
        $documented = $request->{$method}();

        expect(array_keys($documented))->toEqualCanonicalizing(array_keys($request->rules()));

        foreach ($documented as $field => $meta) {
            expect($meta)->toHaveKeys(['description', 'example'], "campo {$field}")
                ->and($meta['description'])->not->toBeEmpty("descrição de {$field}")
                ->and($meta['example'])->not->toBeEmpty("exemplo de {$field}");
        }

        $payload = array_map(static fn (array $meta): mixed => $meta['example'], $documented);

        expect(Validator::make($payload, $request->rules())->passes())->toBeTrue();
    })->with([
        'extrato' => [IndexCommissionRequest::class, 'queryParameters'],
        'fechamento' => [CloseCommissionRequest::class, 'bodyParameters'],
        'resumo' => [SummaryCommissionRequest::class, 'queryParameters'],
    ]);
});
