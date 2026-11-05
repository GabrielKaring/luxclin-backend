<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Models\User;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

final class InsertPatientRecord implements ShouldQueue
{
    use Queueable;

    /**
     * @param  array<string, string>  $attributes
     */
    public function __construct(
        public readonly string $clinicId,
        public readonly ?string $name,
        public readonly array $attributes,
    ) {}

    public function handle(): void
    {
        $this->insert($this->name, $this->attributes);
    }

    /**
     * @param  array<string, string>  $attributes
     */
    private function insert(?string $name, array $attributes): void
    {
        DB::transaction(fn (): User => User::query()->create([...$attributes, 'name' => $name, 'clinic_id' => $this->clinicId]));
    }
}
