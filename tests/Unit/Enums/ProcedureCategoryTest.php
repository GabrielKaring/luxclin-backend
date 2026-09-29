<?php

declare(strict_types=1);

use App\Enums\ProcedureCategory;

describe('ProcedureCategory::distinctInCaseOrder', function (): void {
    it('devolve as categorias presentes uma vez cada, na ordem dos cases, ignorando nulos', function (): void {
        expect(ProcedureCategory::distinctInCaseOrder([
            ProcedureCategory::Other,
            null,
            ProcedureCategory::Facial,
            ProcedureCategory::Injectable,
            ProcedureCategory::Facial,
        ]))->toBe([
            ProcedureCategory::Facial,
            ProcedureCategory::Injectable,
            ProcedureCategory::Other,
        ]);
    });
});
