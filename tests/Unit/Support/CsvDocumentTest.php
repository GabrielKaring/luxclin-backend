<?php

declare(strict_types=1);

use App\Support\CsvDocument;
use App\Support\CsvValue;

const BOM = "\xEF\xBB\xBF";

it('devolve só o BOM quando nada foi escrito', function (): void {
    expect((new CsvDocument)->render())->toBe(BOM);
});

it('separa blocos de colunas diferentes por uma linha em branco', function (): void {
    $csv = (new CsvDocument)
        ->row(['Resumo'])
        ->blankRow()
        ->row(['Detalhe'])
        ->render();

    expect($csv)->toBe(BOM."Resumo\r\n\r\nDetalhe\r\n");
});

it('mantém o dinheiro negativo como número, sem apóstrofa', function (): void {
    $csv = (new CsvDocument)->row([CsvValue::money(-1500.5)])->render();

    expect($csv)->toBe(BOM."-1500,50\r\n");
});

it('escreve inteiro negativo como número, sem apóstrofa', function (): void {
    $csv = (new CsvDocument)->row([-7])->render();

    expect($csv)->toBe(BOM."-7\r\n");
});

it('trata null como célula vazia', function (): void {
    $csv = (new CsvDocument)->row([null, 'x'])->render();

    expect($csv)->toBe(BOM.";x\r\n");
});

it('aspeia a célula que contém o separador', function (): void {
    $csv = (new CsvDocument)->row(['Botox; Preenchimento', 'ok'])->render();

    expect($csv)->toBe(BOM."\"Botox; Preenchimento\";ok\r\n");
});

it('dobra as aspas internas e aspeia a célula', function (): void {
    $csv = (new CsvDocument)->row(['Ana "Aninha" Souza'])->render();

    expect($csv)->toBe(BOM."\"Ana \"\"Aninha\"\" Souza\"\r\n");
});

it('aspeia a célula que contém quebra de linha', function (): void {
    $csv = (new CsvDocument)->row(["Sala 1\nAndar 2"])->render();

    expect($csv)->toBe(BOM."\"Sala 1\nAndar 2\"\r\n");
});

it('neutraliza e aspeia a célula de texto que é fórmula com separador dentro', function (): void {
    $csv = (new CsvDocument)->row(['=SOMA(1;2)'])->render();

    expect($csv)->toBe(BOM."\"'=SOMA(1;2)\"\r\n");
});

it('neutraliza texto que abre com gatilho de fórmula', function (string $text): void {
    $csv = (new CsvDocument)->row([$text])->render();

    expect($csv)->toBe(BOM."'".$text."\r\n");
})->with([
    'igual' => ['=1+1'],
    'mais' => ['+55 11 99999 0000'],
    'menos' => ['-Ana Souza'],
    'arroba' => ['@procedimento'],
    'gatilho depois de espaço' => [' =1+1'],
]);

it('não neutraliza texto cujo gatilho não está na abertura', function (string $text): void {
    $csv = (new CsvDocument)->row([$text])->render();

    expect($csv)->toBe(BOM.$text."\r\n");
})->with([
    'gatilho no meio' => ['Botox 2+1'],
    'apenas espaços' => ['   '],
]);

it('não neutraliza texto que abre com tab, que nunca foi fórmula', function (): void {
    $csv = (new CsvDocument)->row(["\tx"])->render();

    expect($csv)->toBe(BOM."\tx\r\n");
});

it('recusa float cru na linha, para não truncar centavos em silêncio', function (): void {
    expect(fn () => (new CsvDocument)->row([1500.5]))->toThrow(TypeError::class);
});

it('abre com o BOM, separa as colunas por ponto e vírgula e acumula as linhas na ordem em que foram escritas, cada uma terminada em CRLF', function (): void {
    $csv = (new CsvDocument)
        ->row(['Profissional', 'Valor'])
        ->row(['Ana', CsvValue::money(10.0)])
        ->row(['Bruno', CsvValue::money(20.0)])
        ->render();

    expect($csv)->toBe(BOM."Profissional;Valor\r\nAna;10,00\r\nBruno;20,00\r\n");
});
