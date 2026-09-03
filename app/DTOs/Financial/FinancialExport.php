<?php

declare(strict_types=1);

namespace App\DTOs\Financial;

/**
 * Arquivo pronto para download: o conteúdo e o nome com que ele chega ao disco
 * de quem exporta. Os dois andam juntos porque o nome descreve a competência
 * do conteúdo — decidi-lo no controller o desligaria do período exportado.
 */
readonly class FinancialExport
{
    public function __construct(
        public string $filename,
        public string $contents,
    ) {}
}
