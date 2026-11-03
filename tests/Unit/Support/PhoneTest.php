<?php

declare(strict_types=1);

use App\Support\Phone;

it('normaliza o telefone brasileiro para a máscara com DDD', function (string $input, string $expected): void {
    expect(Phone::normalize($input))->toBe($expected);
})->with([
    'celular com DDI sem máscara' => ['5548999998888', '(48) 99999-8888'],
    'celular com DDI mascarado' => ['+55 (48) 99999-8888', '(48) 99999-8888'],
    'celular com espaços' => ['48 99999 8888', '(48) 99999-8888'],
    'celular só com dígitos' => ['48999998888', '(48) 99999-8888'],
    'fixo com DDI' => ['554833334444', '(48) 3333-4444'],
    'fixo mascarado' => ['(48) 3333-4444', '(48) 3333-4444'],
]);

it('recusa o que não forma telefone brasileiro', function (?string $input): void {
    expect(Phone::normalize($input))->toBeNull();
})->with([
    'notação científica com vírgula' => ['5,549E+12'],
    'notação científica com ponto' => ['5.54899E+12'],
    'nove dígitos' => ['999998888'],
    'doze dígitos sem o DDI 55' => ['484899998888'],
    'catorze dígitos' => ['55489999988881'],
    'vazio' => [''],
    'nulo' => [null],
]);
