<?php

declare(strict_types=1);

namespace App\Exceptions;

use App\DTOs\Appointment\ConflictingReservation;
use App\Enums\ResourceConflictKind;
use Exception;
use Illuminate\Database\QueryException;

class ResourceConflictException extends Exception
{
    /** SQLSTATE do PostgreSQL para violação de constraint EXCLUDE. */
    private const EXCLUSION_VIOLATION = '23P01';

    /** SQLSTATE do PostgreSQL para violação de unicidade. */
    private const UNIQUE_VIOLATION = '23505';

    /** Índice que garante um único prontuário por atendimento. */
    private const CLINICAL_RECORD_UNIQUE_INDEX = 'clinical_records_appointment_id_unique';

    /**
     * Constraint de sobreposição → recurso conflitante e mensagem exibida.
     *
     * @var array<string, array{ResourceConflictKind, string}>
     */
    private const OVERLAP_CONSTRAINTS = [
        'appointments_professional_no_overlap' => [ResourceConflictKind::Professional, 'O profissional já possui um agendamento nesse horário.'],
        'appointments_room_no_overlap' => [ResourceConflictKind::Room, 'A sala já está ocupada nesse horário.'],
        'appointment_equipment_no_overlap' => [ResourceConflictKind::Equipment, 'O equipamento necessário está em uso nesse horário.'],
    ];

    /**
     * Identifica o que gerou o conflito e, quando disponíveis, os próximos
     * horários livres do dia (ISO 8601). Ambos são expostos no corpo do 409 para
     * o frontend tratar o feedback e oferecer alternativas.
     *
     * `$appointmentsCount` quantifica o conflito quando o que barra são
     * agendamentos já marcados, e não um recurso ocupado.
     *
     * `$resource` é o agendamento que ocupa o recurso, quando conhecido.
     *
     * @param  list<string>  $suggestions
     */
    public function __construct(
        string $message = 'Conflito de recurso detectado.',
        public readonly ?ResourceConflictKind $conflict = null,
        public readonly array $suggestions = [],
        public readonly ?int $appointmentsCount = null,
        public readonly ?ConflictingReservation $resource = null,
    ) {
        parent::__construct($message);
    }

    /**
     * Copia o conflito anexando os horários sugeridos, preservando mensagem e
     * recurso. Permite calcular as sugestões só depois que o conflito é
     * detectado, sem acoplar o cálculo ao ponto onde a exception é lançada.
     *
     * @param  list<string>  $suggestions
     */
    public function withSuggestions(array $suggestions): self
    {
        return new self($this->getMessage(), $this->conflict, $suggestions, $this->appointmentsCount, $this->resource);
    }

    /**
     * Copia o conflito identificando o agendamento que ocupa o recurso, com a
     * mensagem que o descreve.
     */
    public function blockedBy(ConflictingReservation $resource, string $message): self
    {
        return new self($message, $this->conflict, $this->suggestions, $this->appointmentsCount, $resource);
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

        foreach (self::OVERLAP_CONSTRAINTS as $constraint => [$kind, $message]) {
            if (str_contains($driverMessage, $constraint)) {
                return new self($message, $kind);
            }
        }

        return null;
    }

    public static function isDuplicateClinicalRecord(QueryException $e): bool
    {
        if ($e->getCode() !== self::UNIQUE_VIOLATION) {
            return false;
        }

        return str_contains($e->errorInfo[2] ?? '', self::CLINICAL_RECORD_UNIQUE_INDEX);
    }
}
