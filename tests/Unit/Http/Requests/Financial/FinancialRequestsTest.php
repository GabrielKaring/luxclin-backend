<?php

declare(strict_types=1);

use App\Http\Requests\Financial\CloseCommissionRequest;
use App\Http\Requests\Financial\IndexCommissionRequest;
use App\Http\Requests\Financial\SummaryCommissionRequest;
use App\Rules\ValidPeriod;
use Illuminate\Support\Facades\Validator;

describe('Requests do módulo Financeiro', function (): void {
    it('IndexCommissionRequest valida período e profissional como filtros opcionais', function (): void {
        $rules = (new IndexCommissionRequest)->rules();

        expect(array_keys($rules))->toBe(['period', 'professional_id'])
            ->and($rules['period'][0])->toBe('nullable')
            ->and($rules['period'][1])->toBeInstanceOf(ValidPeriod::class)
            ->and($rules['professional_id'])->toBe(['nullable', 'uuid']);
    });

    it('IndexCommissionRequest não restringe a autorização, delegada ao middleware de papel', function (): void {
        expect((new IndexCommissionRequest)->authorize())->toBeTrue();
    });

    it('IndexCommissionRequest documenta exatamente os filtros que valida', function (): void {
        $request = new IndexCommissionRequest;

        expect(array_keys($request->queryParameters()))
            ->toEqualCanonicalizing(array_keys($request->rules()));
    });

    it('IndexCommissionRequest descreve e exemplifica cada filtro documentado', function (): void {
        foreach ((new IndexCommissionRequest)->queryParameters() as $field => $meta) {
            expect($meta)->toHaveKeys(['description', 'example'], "campo {$field}")
                ->and($meta['description'])->not->toBeEmpty("descrição de {$field}")
                ->and($meta['example'])->not->toBeEmpty("exemplo de {$field}");
        }
    });

    it('os exemplos documentados do IndexCommissionRequest passam nas próprias regras', function (): void {
        $request = new IndexCommissionRequest;

        $payload = array_map(
            static fn (array $meta): mixed => $meta['example'],
            $request->queryParameters(),
        );

        expect(Validator::make($payload, $request->rules())->passes())->toBeTrue();
    });

    it('CloseCommissionRequest exige o período de competência', function (): void {
        $rules = (new CloseCommissionRequest)->rules();

        expect(array_keys($rules))->toBe(['period'])
            ->and($rules['period'][0])->toBe('required')
            ->and($rules['period'][1])->toBeInstanceOf(ValidPeriod::class);
    });

    it('CloseCommissionRequest não restringe a autorização, delegada ao middleware de papel', function (): void {
        expect((new CloseCommissionRequest)->authorize())->toBeTrue();
    });

    it('CloseCommissionRequest documenta exatamente o campo que valida', function (): void {
        $request = new CloseCommissionRequest;

        expect(array_keys($request->bodyParameters()))
            ->toEqualCanonicalizing(array_keys($request->rules()));
    });

    it('CloseCommissionRequest descreve e exemplifica o período documentado', function (): void {
        $meta = (new CloseCommissionRequest)->bodyParameters()['period'];

        expect($meta)->toHaveKeys(['description', 'example'])
            ->and($meta['description'])->not->toBeEmpty()
            ->and($meta['example'])->not->toBeEmpty();
    });

    it('o exemplo documentado do CloseCommissionRequest passa nas próprias regras', function (): void {
        $request = new CloseCommissionRequest;

        $payload = array_map(
            static fn (array $meta): mixed => $meta['example'],
            $request->bodyParameters(),
        );

        expect(Validator::make($payload, $request->rules())->passes())->toBeTrue();
    });

    it('SummaryCommissionRequest valida período e profissional como filtros opcionais', function (): void {
        $rules = (new SummaryCommissionRequest)->rules();

        expect(array_keys($rules))->toBe(['period', 'professional_id'])
            ->and($rules['period'][0])->toBe('nullable')
            ->and($rules['period'][1])->toBeInstanceOf(ValidPeriod::class)
            ->and($rules['professional_id'])->toBe(['nullable', 'uuid']);
    });

    it('SummaryCommissionRequest recusa profissional que não é um uuid', function (): void {
        $request = new SummaryCommissionRequest;

        expect(Validator::make(['professional_id' => 'nao-e-uuid'], $request->rules())->passes())->toBeFalse();
    });

    it('SummaryCommissionRequest aceita a ausência de profissional, para descrever a clínica inteira', function (): void {
        $request = new SummaryCommissionRequest;

        expect(Validator::make(['professional_id' => null], $request->rules())->passes())->toBeTrue();
    });

    it('SummaryCommissionRequest não restringe a autorização, delegada ao middleware de permissão', function (): void {
        expect((new SummaryCommissionRequest)->authorize())->toBeTrue();
    });

    it('SummaryCommissionRequest documenta exatamente o filtro que valida', function (): void {
        $request = new SummaryCommissionRequest;

        expect(array_keys($request->queryParameters()))
            ->toEqualCanonicalizing(array_keys($request->rules()));
    });

    it('SummaryCommissionRequest descreve e exemplifica o período documentado', function (): void {
        $meta = (new SummaryCommissionRequest)->queryParameters()['period'];

        expect($meta)->toHaveKeys(['description', 'example'])
            ->and($meta['description'])->not->toBeEmpty()
            ->and($meta['example'])->not->toBeEmpty();
    });

    it('o exemplo documentado do SummaryCommissionRequest passa nas próprias regras', function (): void {
        $request = new SummaryCommissionRequest;

        $payload = array_map(
            static fn (array $meta): mixed => $meta['example'],
            $request->queryParameters(),
        );

        expect(Validator::make($payload, $request->rules())->passes())->toBeTrue();
    });

    it('SummaryCommissionRequest aceita a ausência de período, para cair no mês corrente', function (): void {
        $request = new SummaryCommissionRequest;

        expect(Validator::make([], $request->rules())->passes())->toBeTrue();
    });

    it('SummaryCommissionRequest recusa período fora do formato YYYY-MM', function (string $period): void {
        $request = new SummaryCommissionRequest;

        expect(Validator::make(['period' => $period], $request->rules())->passes())->toBeFalse();
    })->with(['2026-13', '2026-00', '2026-1', '05/2026', 'abc']);

    it('o exemplo de período documentado é um mês de competência real', function (string $class, string $method): void {
        $example = (new $class)->{$method}()['period']['example'];

        expect($example)->toMatch('/^\d{4}-(0[1-9]|1[0-2])$/');
    })->with([
        'extrato' => [IndexCommissionRequest::class, 'queryParameters'],
        'fechamento' => [CloseCommissionRequest::class, 'bodyParameters'],
        'resumo' => [SummaryCommissionRequest::class, 'queryParameters'],
    ]);
});
