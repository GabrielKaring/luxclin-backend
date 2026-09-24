<?php

declare(strict_types=1);

namespace App\Services\Pdf\Contracts;

/**
 * Transforma uma view Blade no binário de um PDF.
 */
interface PdfRendererInterface
{
    /**
     * @param  array<string, mixed>  $data
     */
    public function render(string $view, array $data): string;
}
