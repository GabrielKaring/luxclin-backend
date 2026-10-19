<?php

declare(strict_types=1);

namespace App\Enums;

use App\Models\Equipment;
use App\Models\Procedure;
use App\Models\Room;

/**
 * Os recursos que um agendamento reserva e que podem ser desativados sem que os
 * compromissos já marcados sumam junto.
 */
enum ClinicResourceType: string
{
    case Room = 'room';
    case Equipment = 'equipment';
    case Procedure = 'procedure';

    /**
     * @return list<self>
     */
    public static function maintainable(): array
    {
        return array_values(array_filter(self::cases(), fn (self $type): bool => $type->isMaintainable()));
    }

    /**
     * @param  class-string  $modelClass
     */
    public static function fromModelClass(string $modelClass): self
    {
        return match ($modelClass) {
            Room::class => self::Room,
            Equipment::class => self::Equipment,
            Procedure::class => self::Procedure,
        };
    }

    public function isMaintainable(): bool
    {
        return match ($this) {
            self::Room, self::Equipment => true,
            self::Procedure => false,
        };
    }

    /**
     * @return class-string
     */
    public function modelClass(): string
    {
        return match ($this) {
            self::Room => Room::class,
            self::Equipment => Equipment::class,
            self::Procedure => Procedure::class,
        };
    }
}
