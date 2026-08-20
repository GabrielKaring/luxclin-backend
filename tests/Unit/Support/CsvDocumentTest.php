<?php

declare(strict_types=1);

use App\Support\CsvDocument;
use App\Support\CsvValue;
use Carbon\CarbonImmutable;


const BOM = "\xEF\xBB\xBF";

it('abre o arquivo com o BOM de UTF-8', function (): void {
    $csv = (new CsvDocument)->row(['Profissional'])->render();

    expect($csv)->toStartWith(BOM);
});

it('separa as colunas por ponto e vírgula', function (): void {
    $csv = (new CsvDocument)->row(['Profissional', 'Procedimento', 'Valor'])->render();

    expect($csv)->toBe(BOM."Profissional;Procedimento;Valor\r\n");
});

it('termina cada linha com CRLF, inclusive a última', function (): void {
    $csv = (new CsvDocument)->row(['a'])->row(['b'])->render();

    expect($csv)->toBe(BOM."a\r\nb\r\n");
});

it('não usa LF solto como fim de linha', function (): void {
    $csv = (new CsvDocument)->row(['a'])->row(['b'])->render();

    expect(preg_match('/(?<!\r)\n/', $csv))->toBe(0);
});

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

it('preserva acento na célula de texto', function (): void {
    $csv = (new CsvDocument)->row(['Aplicação de Toxina Botulínica'])->render();

    expect($csv)->toBe(BOM."Aplicação de Toxina Botulínica\r\n");
});

it('escreve o dinheiro da célula de valor como número em pt-BR', function (): void {
    $csv = (new CsvDocument)->row([CsvValue::money(1234.5)])->render();

    expect($csv)->toBe(BOM."1234,50\r\n");
});

it('mantém o dinheiro negativo como número, sem apóstrofa', function (): void {
    $csv = (new CsvDocument)->row([CsvValue::money(-1500.5)])->render();

    expect($csv)->toBe(BOM."-1500,50\r\n");
});

it('escreve a data da célula de valor em dd/mm/aaaa', function (): void {
    $csv = (new CsvDocument)->row([CsvValue::date(CarbonImmutable::parse('2026-05-14'))])->render();

    expect($csv)->toBe(BOM."14/05/2026\r\n");
});

it('escreve inteiro negativo como número, sem apóstrofa', function (): void {
    $csv = (new CsvDocument)->row([-7])->render();

    expect($csv)->toBe(BOM."-7\r\n");
});

it('escreve inteiro positivo sem formatação', function (): void {
    $csv = (new CsvDocument)->row([42])->render();

    expect($csv)->toBe(BOM."42\r\n");
});

it('trata null como célula vazia', function (): void {
    $csv = (new CsvDocument)->row([null, 'x'])->render();

    expect($csv)->toBe(BOM.";x\r\n");
});

it('trata string vazia como célula vazia', function (): void {
    $csv = (new CsvDocument)->row(['', ''])->render();

    expect($csv)->toBe(BOM.";\r\n");
});

it('escreve linha de uma única célula sem separador', function (): void {
    $csv = (new CsvDocument)->row(['Comissões do mês'])->render();

    expect($csv)->toBe(BOM."Comissões do mês\r\n");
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

it('deixa sem aspas a célula que não contém separador, aspas nem quebra de linha', function (): void {
    $csv = (new CsvDocument)->row(['Ana Souza, Dra.'])->render();

    expect($csv)->toBe(BOM."Ana Souza, Dra.\r\n");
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
    'gatilho depois de vários espaços' => ['   -Ana'],
]);

it('não neutraliza texto cujo gatilho não está na abertura', function (string $text): void {
    $csv = (new CsvDocument)->row([$text])->render();

    expect($csv)->toBe(BOM.$text."\r\n");
})->with([
    'gatilho no meio' => ['Botox 2+1'],
    'gatilho no fim' => ['Ana-'],
    'e-mail no meio' => ['contato ana@clinica.com'],
    'apenas espaços' => ['   '],
]);

it('não neutraliza texto que abre com tab, que nunca foi fórmula', function (): void {
    $csv = (new CsvDocument)->row(["\tx"])->render();

    expect($csv)->toBe(BOM."\tx\r\n");
});

it('recusa float cru na linha, para não truncar centavos em silêncio', function (): void {
    expect(fn () => (new CsvDocument)->row([1500.5]))->toThrow(TypeError::class);
});

it('recusa booleano na linha, que não tem representação de planilha', function (): void {
    expect(fn () => (new CsvDocument)->row([true]))->toThrow(TypeError::class);
});

it('acumula as linhas na ordem em que foram escritas', function (): void {
    $csv = (new CsvDocument)
        ->row(['Profissional', 'Valor'])
        ->row(['Ana', CsvValue::money(10.0)])
        ->row(['Bruno', CsvValue::money(20.0)])
        ->render();

    expect($csv)->toBe(BOM."Profissional;Valor\r\nAna;10,00\r\nBruno;20,00\r\n");
});

it('devolve a si mesmo para permitir encadeamento', function (): void {
    $document = new CsvDocument;

    expect($document->row(['a']))->toBe($document)
        ->and($document->blankRow())->toBe($document);
});

it('não altera o arquivo quando render é chamado duas vezes', function (): void {
    $document = (new CsvDocument)->row(['a']);

    expect($document->render())->toBe($document->render());
});
