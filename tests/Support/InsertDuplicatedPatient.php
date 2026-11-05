<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Models\User;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

final class InsertDuplicatedPatient implements ShouldQueue
{
    use Queueable;

    /**
     * @param  array<string, string>  $patient
     */
    public function __construct(
        public readonly string $clinicId,
        public readonly array $patient,
    ) {}

    public function handle(): void
    {
        DB::transaction(fn (): User => User::query()->create([...$this->patient, 'clinic_id' => $this->clinicId]));
    }
}
