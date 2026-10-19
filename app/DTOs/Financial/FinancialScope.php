<?php

declare(strict_types=1);

namespace App\DTOs\Financial;

/**
 * Recorte efetivo de uma leitura do financeiro, depois de aplicada a regra de
 * quem enxerga o quê.
 *
 * O que a borda pediu e o que o domínio concedeu não são a mesma coisa: quem
 * não tem financial.view-reports e filtra por um colega é recolhido para si
 * mesmo. Sem esse recorte materializado, cada bloco do relatório resolveria o
 * filtro por conta própria — e o resumo passaria a descrever um conjunto
 * diferente do extrato.
 */
readonly class FinancialScope
{
    public function __construct(
        public ?string $professionalId,
        public string $period,
    ) {}
}
