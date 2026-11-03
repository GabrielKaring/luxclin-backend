<?php

declare(strict_types=1);

use App\Support\CsvDocument;
use App\Support\CsvReader;

function csvReaderOver(string $contents): CsvReader
{
    $stream = fopen('php://memory', 'r+');
    fwrite($stream, $contents);
    rewind($stream);

    return new CsvReader($stream);
}

it('detecta o separador pelo cabeçalho, ignorando o que está entre aspas', function (string $header, array $expected): void {
    expect(csvReaderOver($header."\r\n")->header())->toBe($expected);
})->with([
    'ponto e vírgula' => ['Nome;CPF;Telefone', ['Nome', 'CPF', 'Telefone']],
    'vírgula' => ['Nome,CPF,Telefone', ['Nome', 'CPF', 'Telefone']],
    'vírgula dentro de aspas não conta' => ['"Nome, completo";CPF', ['Nome, completo', 'CPF']],
    'ponto e vírgula dentro de aspas não conta' => ['"Obs; geral",Nome,CPF', ['Obs; geral', 'Nome', 'CPF']],
    'empate fica com ponto e vírgula' => ['Nome;Sobrenome,Mãe', ['Nome', 'Sobrenome,Mãe']],
]);

it('lê célula entre aspas com quebra de linha e aspas dobradas sem perder a linha física dos registros seguintes', function (): void {
    $csv = "Nome;Observações\r\n"
        ."Ana;\"linha 1\nlinha 2 com \"\"aspas\"\"\"\r\n"
        ."Bia;x\r\n";

    expect(iterator_to_array(csvReaderOver($csv)->records()))->toBe([
        2 => ['Ana', "linha 1\nlinha 2 com \"aspas\""],
        4 => ['Bia', 'x'],
    ]);
});

it('remove o BOM e converte para UTF-8 cada registro gravado em Windows-1252', function (): void {
    $legacy = static fn (string $text): string => mb_convert_encoding($text, 'Windows-1252', 'UTF-8');
    $csv = "\xEF\xBB\xBF".$legacy("Nome;Gênero\r\n")
        ."Maria da Conceição;Feminino\r\n"
        .$legacy("João Conceição;Masculino\r\n");

    $reader = csvReaderOver($csv);

    expect($reader->header())->toBe(['Nome', 'Gênero'])
        ->and(iterator_to_array($reader->records()))->toBe([
            2 => ['Maria da Conceição', 'Feminino'],
            3 => ['João Conceição', 'Masculino'],
        ]);
});

it('converte sem esvaziar nem perder o registro Windows-1252 cuja célula termina em maiúscula acentuada antes de célula que começa com símbolo', function (): void {
    $csv = "Nome;Obs;Extra\r\n"
        ."MARIA IRM\xC3;\xBAref\r\n"
        ."ANA;L\xC3;\x96x\r\n";

    expect(iterator_to_array(csvReaderOver($csv)->records()))->toBe([
        2 => ['MARIA IRMÃ', 'ºref'],
        3 => ['ANA', 'LÃ', '–x'],
    ]);
});

it('devolve igual o que o CsvDocument escreveu, desfazendo a apóstrofa contra fórmula', function (): void {
    $row = ['=SOMA(A1)', '+55 48 99999-8888', '-negativo', '@usuario', "'citação", 'Ana; "Bia"', "linha 1\nlinha 2"];
    $csv = (new CsvDocument)->row(['A', 'B', 'C', 'D', 'E', 'F', 'G'])->row($row)->render();

    expect(iterator_to_array(csvReaderOver($csv)->records(), false))->toBe([$row]);
});

it('tira o branco das pontas de cada célula', function (string $row): void {
    expect(iterator_to_array(csvReaderOver("Nome;CPF\r\n{$row}\r\n")->records()))
        ->toBe([2 => ['Ana Souza', '123']]);
})->with([
    'espaço e tabulação' => ["  Ana Souza \t; 123 "],
    'espaço não separável' => ["\u{00A0}Ana Souza\u{00A0};\u{00A0}123\u{00A0}"],
    'byte nulo' => ["\0Ana Souza\0;123\0"],
]);

it('lê sem exceção a célula com dezenas de milhares de brancos nas pontas e no meio, preservando os do meio', function (): void {
    $blanks = str_repeat(" \u{00A0}\t", 50_000);
    $row = [$blanks.'Ana', 'a'.$blanks.'b', 'Bia'.$blanks, $blanks, 'fim'];

    expect(iterator_to_array(csvReaderOver("A;B;C;D;E\r\n".implode(';', $row)."\r\n")->records()))
        ->toBe([2 => ['Ana', 'a'.$blanks.'b', 'Bia', '', 'fim']]);
});

it('preserva o à colado ao espaço não separável no fim da célula', function (): void {
    expect(iterator_to_array(csvReaderOver("Nome;Obs\r\nMaria à;à\u{00A0}\r\n")->records()))
        ->toBe([2 => ['Maria à', 'à']]);
});

it('desfaz a apóstrofa contra fórmula mesmo com espaço não separável entre ela e o gatilho', function (): void {
    expect(iterator_to_array(csvReaderOver("Nome;Obs\r\nAna;'\u{00A0}=SOMA(A1)\r\n")->records()))
        ->toBe([2 => ['Ana', '=SOMA(A1)']]);
});

describe('registros em branco', function (): void {
    $csv = "Nome;CPF\r\n"
        ."Ana;1\r\n"
        .";;;;\r\n"
        ."\r\n"
        ."  ;  \r\n"
        ."Bia;2\r\n";

    it('pula o registro todo vazio sem deslocar a numeração das linhas', function () use ($csv): void {
        expect(iterator_to_array(csvReaderOver($csv)->records()))->toBe([
            2 => ['Ana', '1'],
            6 => ['Bia', '2'],
        ]);
    });

    it('conta só os registros não vazios depois do cabeçalho', function () use ($csv): void {
        expect(csvReaderOver($csv)->count())->toBe(2);
    });

    it('começa a leitura na linha física pedida', function () use ($csv): void {
        expect(iterator_to_array(csvReaderOver($csv)->records(3)))->toBe([6 => ['Bia', '2']]);
    });
});
