<?php

declare(strict_types=1);

use App\Http\Requests\Clinic\UpdateClinicSettingsRequest;
use Illuminate\Support\Facades\Validator;

it('documenta exatamente os campos que valida', function (): void {
    $request = new UpdateClinicSettingsRequest;

    expect(array_keys($request->bodyParameters()))
        ->toEqualCanonicalizing(array_keys($request->rules()));
});

it('descreve e exemplifica cada campo documentado', function (): void {
    foreach ((new UpdateClinicSettingsRequest)->bodyParameters() as $field => $meta) {
        expect($meta)->toHaveKeys(['description', 'example'], "campo {$field}")
            ->and($meta['description'])->not->toBeEmpty("descrição de {$field}");
    }
});

it('os exemplos documentados passam nas próprias regras de validação', function (): void {
    $request = new UpdateClinicSettingsRequest;

    $payload = array_map(
        static fn (array $meta): mixed => $meta['example'],
        $request->bodyParameters(),
    );

    expect(Validator::make($payload, $request->rules())->passes())->toBeTrue();
});
