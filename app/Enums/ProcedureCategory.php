<?php

declare(strict_types=1);

namespace App\Enums;

enum ProcedureCategory: string
{
    case Facial = 'facial';
    case Body = 'body';
    case Technology = 'technology';
    case Injectable = 'injectable';
    case Evaluation = 'evaluation';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::Facial => 'Facial',
            self::Body => 'Corporal',
            self::Technology => 'Tecnologia',
            self::Injectable => 'Injetáveis',
            self::Evaluation => 'Avaliação',
            self::Other => 'Outros',
        };
    }
}
