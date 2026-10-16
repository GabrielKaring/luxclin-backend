<?php

declare(strict_types=1);

namespace App\DTOs\Clinic;

readonly class NoticeRecipients
{
    public function __construct(
        public array $users,
        public bool $admin,
    ) {}
}
