<?php

declare(strict_types=1);

namespace App\Enums;

enum DataSubjectRequestChannel: string
{
    case InPerson = 'in_person';
    case Phone = 'phone';
    case Email = 'email';
    case Whatsapp = 'whatsapp';
    case Other = 'other';
}
