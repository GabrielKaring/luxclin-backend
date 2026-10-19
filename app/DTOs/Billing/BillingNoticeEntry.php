<?php

declare(strict_types=1);

namespace App\DTOs\Billing;

use App\Enums\ClinicNotice;
use App\Enums\NoticeDelivery;

readonly class BillingNoticeEntry
{
    public function __construct(
        public string $clinicId,
        public ?ClinicNotice $notice,
        public NoticeDelivery $delivery,
    ) {}
}
