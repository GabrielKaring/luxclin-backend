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

    /**
     * @param  iterable<?self>  $categories
     * @return list<self>
     */
    public static function distinctInCaseOrder(iterable $categories): array
    {
        $present = [];

        foreach ($categories as $category) {
            if ($category !== null) {
                $present[$category->value] = true;
            }
        }

        return array_values(array_filter(
            self::cases(),
            fn (self $category): bool => isset($present[$category->value]),
        ));
    }
}
