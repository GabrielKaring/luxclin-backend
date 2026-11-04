<?php

declare(strict_types=1);

use App\Http\Requests\Clinic\UpdateClinicSettingsRequest;
use Illuminate\Support\Facades\Validator;

function fieldsRefusedWhenSent(UpdateClinicSettingsRequest $request): array
{
    return array_keys(array_filter(
        $request->rules(),
        static fn (array $rules): bool => in_array('missing', $rules, true),
    ));
}

it('documenta exatamente os campos que valida, descreve cada um e dá exemplos que passam nas próprias regras', function (): void {
    $request = new UpdateClinicSettingsRequest;

    expect(array_keys($request->bodyParameters()))
        ->toEqualCanonicalizing(array_keys($request->rules()));

    foreach ($request->bodyParameters() as $field => $meta) {
        expect($meta)->toHaveKeys(['description', 'example'], "campo {$field}")
            ->and($meta['description'])->not->toBeEmpty("descrição de {$field}");
    }

    $payload = array_map(
        static fn (array $meta): mixed => $meta['example'],
        array_diff_key($request->bodyParameters(), array_flip(fieldsRefusedWhenSent($request))),
    );

    expect(Validator::make($payload, $request->rules())->passes())->toBeTrue();
});

it('documenta a janela única de topo como recusada com 422', function (): void {
    $request = new UpdateClinicSettingsRequest;

    expect(fieldsRefusedWhenSent($request))->toEqualCanonicalizing(['opening_time', 'closing_time']);

    foreach (fieldsRefusedWhenSent($request) as $field) {
        expect($request->bodyParameters()[$field]['description'])->toStartWith('Recusado com 422');
    }
});
