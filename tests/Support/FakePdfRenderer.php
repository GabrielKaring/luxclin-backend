<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Services\Pdf\Contracts\PdfRendererInterface;

/**
 * Renderizador de PDF que só guarda a view e os dados recebidos.
 *
 * Não passa pela Blade nem pelo dompdf: erro de template ou de layout não
 * aparece aqui. Quem cobre a view renderiza a Blade direto.
 */
class FakePdfRenderer implements PdfRendererInterface
{
    public const CONTENTS = "%PDF-1.7\nfake";

    /** @var list<array{view: string, data: array<string, mixed>}> */
    private array $renders = [];

    public function render(string $view, array $data): string
    {
        $this->renders[] = ['view' => $view, 'data' => $data];

        return self::CONTENTS;
    }

    /** @return list<array{view: string, data: array<string, mixed>}> */
    public function renders(): array
    {
        return $this->renders;
    }

    /** @return array<string, mixed> */
    public function lastData(): array
    {
        return end($this->renders)['data'] ?? [];
    }
}
