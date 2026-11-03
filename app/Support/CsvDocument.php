<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Planilha CSV destinada ao Excel e ao Google Sheets em português.
 *
 * As escolhas de formato vêm de abrir o arquivo sem retrabalho, não de gosto:
 * o BOM é o que faz o Excel ler UTF-8 em vez de latin-1 e preservar os
 * acentos; o ponto e vírgula é o separador de lista que o Excel pt-BR já
 * espera, então o assistente de importação não aparece; o CRLF é o fim de
 * linha que o Excel pede e o Sheets tolera; e dinheiro e data saem por
 * CsvValue, que os formata como valor em vez de texto.
 *
 * A linha `sep=;` fica de fora de propósito: o Sheets a mostraria como uma
 * linha de lixo, e depois do BOM o Excel não a reconhece de forma confiável.
 */
final class CsvDocument
{
    private const SEPARATOR = ';';

    private const EOL = "\r\n";

    public const BOM = "\xEF\xBB\xBF";

    public const CONTENT_TYPE = 'text/csv; charset=utf-8';

    public const FORMULA_TRIGGERS = '=+-@';

    /** @var list<string> */
    private array $lines = [];

    /**
     * @param  list<string|int|CsvValue|null>  $cells
     */
    public function row(array $cells): self
    {
        $rendered = [];

        // Laço de propósito: pelo array_map o callback roda em modo coercivo, e float viraria int em silêncio.
        foreach ($cells as $cell) {
            $rendered[] = $this->cell($cell);
        }

        $this->lines[] = implode(self::SEPARATOR, $rendered);

        return $this;
    }

    public function blankRow(): self
    {
        $this->lines[] = '';

        return $this;
    }

    public function render(): string
    {
        if ($this->lines === []) {
            return self::BOM;
        }

        return self::BOM.implode(self::EOL, $this->lines).self::EOL;
    }

    private function cell(string|int|CsvValue|null $cell): string
    {
        if ($cell instanceof CsvValue) {
            return $this->escape($cell->value);
        }

        if (is_int($cell)) {
            return $this->escape((string) $cell);
        }

        return $this->escape($this->neutralize((string) ($cell ?? '')));
    }

    private function neutralize(string $value): string
    {
        $opening = ltrim($value);

        if ($opening === '' || strpbrk($opening[0], self::FORMULA_TRIGGERS) === false) {
            return $value;
        }

        return "'".$value;
    }

    private function escape(string $value): string
    {
        if (strpbrk($value, "\";\r\n") === false) {
            return $value;
        }

        return '"'.str_replace('"', '""', $value).'"';
    }
}
