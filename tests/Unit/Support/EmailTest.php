<?php

declare(strict_types=1);

use App\Support\Email;

it('canoniza o endereço baixando a caixa e aparando as pontas', function (string $raw, string $expected): void {
    expect(Email::normalize($raw))->toBe($expected);
})->with([
    'caixa mista no domínio e na parte local' => ['Recepcao@Clinica.com.BR', 'recepcao@clinica.com.br'],
    'tudo em maiúsculas' => ['ANA@CLINICA.COM', 'ana@clinica.com'],
    'espaço nas duas pontas' => ['  ana@clinica.com  ', 'ana@clinica.com'],
    'tabulação e quebra de linha nas pontas' => ["\t ANA@Clinica.com \n", 'ana@clinica.com'],
    'já canônico' => ['ana@clinica.com', 'ana@clinica.com'],
    'acento fora do ASCII' => ['ANA@CLÍNICA.COM', 'ana@clínica.com'],
    'sufixo com sinal de mais' => ['Ana+Tag@Clinica.com', 'ana+tag@clinica.com'],
    'string vazia' => ['', ''],
    'só espaços' => ['   ', ''],
]);

it('não muda mais nada ao canonizar o que já foi canonizado', function (): void {
    $once = Email::normalize('  Recepcao@Clinica.com.BR ');

    expect(Email::normalize($once))->toBe($once)
        ->and(Email::normalize(Email::normalize($once)))->toBe($once);
});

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
    'três arrobas' => ['ana@dominio@extra@mais.com', null],
    'lado esquerdo vazio' => ['@dominio.com', null],
    'lado direito vazio' => ['ana@', null],
    'caixa alta normalizada' => ['Ana@DOMINIO.COM.BR', 'dominio.com.br'],
    'espaços nas pontas' => ['  ana@dominio.com  ', 'dominio.com'],
    'padrão' => ['ana@dominio.com', 'dominio.com'],
]);
