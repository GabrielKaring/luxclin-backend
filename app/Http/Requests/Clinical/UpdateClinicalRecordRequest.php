<?php

declare(strict_types=1);

namespace App\Http\Requests\Clinical;

/**
 * A atualização de rascunho aceita exatamente os mesmos campos e regras da
 * criação; a restrição a rascunhos é regra de negócio do Service.
 */
class UpdateClinicalRecordRequest extends StoreClinicalRecordRequest {}
