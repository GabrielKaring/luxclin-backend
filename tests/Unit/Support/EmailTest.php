<?php

declare(strict_types=1);

use App\Support\Email;

it('canoniza o endereço baixando a caixa e aparando as pontas', function (string $raw, string $expected): void {
    expect(Email::normalize($raw))->toBe($expected);
})->with([
    'caixa mista no domínio e na parte local' => ['Recepcao@Clinica.com.BR', 'recepcao@clinica.com.br'],
    'tabulação e quebra de linha nas pontas' => ["\t ANA@Clinica.com \n", 'ana@clinica.com'],
    'acento fora do ASCII' => ['ANA@CLÍNICA.COM', 'ana@clínica.com'],
]);

it('mantém distintos dois endereços que diferem fora da caixa', function (): void {
    expect(Email::normalize('Ana@Clinica.com'))->not->toBe(Email::normalize('Ana2@Clinica.com'))
        ->and(Email::normalize('ana@clinica.com'))->not->toBe(Email::normalize('ana@clinica.com.br'))
        ->and(Email::normalize('an a@clinica.com'))->toBe('an a@clinica.com');
});

it('extrai o domínio em minúsculas, ou nulo quando não há exatamente uma arroba com texto dos dois lados', function (string $email, ?string $expected): void {
    expect(Email::domain($email))->toBe($expected);
})->with([
    'sem arroba' => ['naoehemail.com', null],
    'duas arrobas' => ['ana@dominio@extra.com', null],
    'lado esquerdo vazio' => ['@dominio.com', null],
    'lado direito vazio' => ['ana@', null],
    'caixa alta normalizada' => ['Ana@DOMINIO.COM.BR', 'dominio.com.br'],
]);

it('reconhece domínio reservado por RFC, direto ou como subdomínio', function (string $domain): void {
    expect(Email::isReservedDomain($domain))->toBeTrue();
})->with([
    'TLD test' => ['foo.test'],
    'subdomínio de example.com' => ['sub.example.com'],
    'example.com exato' => ['example.com'],
    'caixa alta e espaços em volta' => ['  EXAMPLE.COM  '],
]);

it('não reconhece como reservado um domínio real que só se parece', function (string $domain): void {
    expect(Email::isReservedDomain($domain))->toBeFalse();
})->with([
    'test.com não é o TLD test' => ['test.com'],
    'example.com.br não é o second-level reservado' => ['example.com.br'],
    'notexample.com não é example.com' => ['notexample.com'],
]);
