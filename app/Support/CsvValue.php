<?php

declare(strict_types=1);

namespace App\Support;

use Carbon\CarbonInterface;

/**
 * Célula que a planilha deve interpretar como valor, e não como texto —
 * dinheiro e data já formatados em pt-BR.
 *
 * Existir como tipo é o que separa esta célula do texto livre da clínica: o
 * texto é neutralizado contra fórmula antes de sair, e o valor não pode ser,
 * porque dinheiro negativo começa com "-" e a neutralização o transformaria
 * em texto na planilha.
 */
final readonly class CsvValue
{
    private function __construct(public string $value) {}

    /** Sem símbolo de moeda e sem separador de milhar: o que chega é número. */
    public static function money(float $amount): self
    {
        return new self(number_format($amount, 2, ',', ''));
    }

    /**
     * Percentual com o símbolo, que é como a planilha pt-BR reconhece a taxa.
     * Casa decimal sobrando é cortada para o percentual sair igual ao que a
     * tela mostra: 10% e não 10,00%.
     */
    public static function percent(float $rate): self
    {
        $formatted = rtrim(rtrim(number_format($rate, 2, ',', ''), '0'), ',');

        return new self($formatted.'%');
    }

    /**
     * A data já chega no fuso certo: converter competência é decisão de
     * domínio, e não desta célula.
     */
    public static function date(CarbonInterface $date): self
    {
        return new self($date->format('d/m/Y'));
    }
}
