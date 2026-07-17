<?php

declare(strict_types=1);

namespace App\Exceptions;

use Exception;
use Illuminate\Database\QueryException;

class ResourceConflictException extends Exception
{
    /** SQLSTATE do PostgreSQL para violação de constraint EXCLUDE. */
    private const EXCLUSION_VIOLATION = '23P01';

    /**
     * Constraint de sobreposição → recurso conflitante e mensagem exibida.
     *
     * @var array<string, array{string, string}>
     */
    private const OVERLAP_CONSTRAINTS = [
        'appointments_professional_no_overlap' => ['professional', 'O profissional já possui um agendamento nesse horário.'],
        'appointments_room_no_overlap' => ['room', 'A sala já está ocupada nesse horário.'],
        'appointments_equipment_no_overlap' => ['equipment', 'O equipamento necessário está em uso nesse horário.'],
    ];

    /**
     * Identifica qual recurso gerou o conflito (ex.: 'professional', 'room',
     * 'equipment'). Exposto no corpo do 409 para o frontend tratar o feedback.
     */
    public function __construct(
        string $message = 'Conflito de recurso detectado.',
        public readonly ?string $conflict = null,
    ) {
        parent::__construct($message);
    }

    /**
     * Converte a violação de uma constraint de sobreposição no conflito
     * equivalente; devolve null quando o erro é outro, cabendo a quem chama
     * relançar o original.
     *
     * Lê a mensagem do driver, e não a do QueryException: esta interpola os
     * bindings no SQL, então um campo de texto contendo o nome de uma constraint
     * apontaria o recurso errado.
     */
    public static function fromOverlapViolation(QueryException $e): ?self
    {
        if ($e->getCode() !== self::EXCLUSION_VIOLATION) {
            return null;
        }

        $driverMessage = $e->errorInfo[2] ?? '';

        foreach (self::OVERLAP_CONSTRAINTS as $constraint => [$resource, $message]) {
            if (str_contains($driverMessage, $constraint)) {
                return new self($message, $resource);
            }
        }

        return null;
    }
}
