<?php

declare(strict_types=1);

namespace App\Repositories\Attributes;

use Attribute;

/**
 * Marca o método de repositório de usuário que não recebe a clínica, com o motivo. O teste de
 * arquitetura do isolamento do User reprova método sem clínica que não traga esta marca.
 */
#[Attribute(Attribute::TARGET_METHOD)]
final class WithoutClinic
{
    public function __construct(public readonly string $reason) {}
}
