<?php

declare(strict_types=1);

namespace App\Repositories\Contracts;

use App\Enums\ClinicNotice;
use App\Models\ClinicNoticeMark;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

interface ClinicNoticeMarkRepositoryInterface
{
    public function exists(string $clinicId, ClinicNotice $notice, string $cycleKey): bool;

    public function sent(string $clinicId, ClinicNotice $notice, string $cycleKey): bool;

    public function record(string $clinicId, ClinicNotice $notice, string $cycleKey, int $recipients, bool $sentToAdmin, CarbonInterface $sentAt): bool;

    public function recordAttempt(string $clinicId, ClinicNotice $notice, string $cycleKey, ?array $payload, CarbonInterface $at): ?ClinicNoticeMark;

    public function pendingPayload(string $clinicId, ClinicNotice $notice, string $cycleKey): ?array;

    /**
     * @return Collection<int, ClinicNoticeMark>
     */
    public function pendingAttemptedBefore(CarbonInterface $before): Collection;

    public function abandon(ClinicNoticeMark $mark, CarbonInterface $at): void;

    public function release(ClinicNoticeMark $mark): void;
}
