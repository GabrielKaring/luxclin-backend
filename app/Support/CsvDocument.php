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

    private const BOM = "\xEF\xBB\xBF";

    /**
     * Caracteres que fazem a planilha tratar a célula como fórmula. O texto da
     * clínica é aberto na máquina de outra pessoa, então ele nunca sai cru.
     *
     * Tab e CR ficam fora porque o teste ignora o branco à frente: eles nunca
     * chegam a ser o caractere examinado.
     */
    private const FORMULA_TRIGGERS = '=+-@';

    /** @var list<string> */
    private array $lines = [];

    /**
     * Só texto é neutralizado contra fórmula; int e CsvValue atravessam como
     * valor. Float não entra: dinheiro é CsvValue::money(), que decide os
     * centavos e a vírgula decimal.
     *
     * O laço é chamada direta de propósito. Passar o callback a array_map faria
     * o PHP invocá-lo em modo coercivo — o strict_types deste arquivo não
     * alcança callback chamado por função interna —, e ali float virava int em
     * silêncio, truncando os centavos em vez de estourar.
     *
     * @param  list<string|int|CsvValue|null>  $cells
     */
    public function row(array $cells): self
    {
        $rendered = [];

        foreach ($cells as $cell) {
            $rendered[] = $this->cell($cell);
        }

        $this->lines[] = implode(self::SEPARATOR, $rendered);

        return $this;
    }

    /** Separa os blocos do arquivo: cada bloco tem colunas próprias. */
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

    /** Escapar vale para toda célula; neutralizar, só para texto. */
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

    /**
     * A apóstrofa é o que faz a planilha guardar o conteúdo como texto. Só
     * entra quando o valor abre com gatilho de fórmula, o que em nome de
     * pessoa ou de procedimento não acontece na prática.
     */
    private function neutralize(string $value): string
    {
        $opening = ltrim($value);

        if ($opening === '' || strpbrk($opening[0], self::FORMULA_TRIGGERS) === false) {
            return $value;
        }

        return "'".$value;
    }

    /**
     * Célula que contém o separador, aspas ou quebra de linha vai entre aspas,
     * com as aspas internas dobradas — do contrário o campo vaza para a coluna
     * seguinte.
     */
    private function escape(string $value): string
    {
        if (strpbrk($value, "\";\r\n") === false) {
            return $value;
        }

        return '"'.str_replace('"', '""', $value).'"';
    }
}
