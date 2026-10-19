<?php

declare(strict_types=1);

namespace App\Services\Pdf;

use App\Services\Pdf\Contracts\PdfRendererInterface;
use Barryvdh\DomPDF\Facade\Pdf;

class DompdfRenderer implements PdfRendererInterface
{
    public function render(string $view, array $data): string
    {
        return Pdf::loadView($view, $data)
            ->setPaper('a4')
            ->setOption('isFontSubsettingEnabled', true)
            ->output();
    }
}
