<?php

declare(strict_types=1);

use App\Http\Requests\Clinic\UpdateClinicSettingsRequest;
use Illuminate\Support\Facades\Validator;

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
        $request->bodyParameters(),
    );

    expect(Validator::make($payload, $request->rules())->passes())->toBeTrue();
});
