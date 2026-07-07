<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Clinic;
use App\Models\ClinicalRecord;
use App\Models\ClinicalRecordAddendum;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ClinicalRecordAddendum>
 */
class ClinicalRecordAddendumFactory extends Factory
{
    protected $model = ClinicalRecordAddendum::class;

    public function definition(): array
    {
        return [
            'clinic_id' => Clinic::factory(),
            'clinical_record_id' => ClinicalRecord::factory(),
            'author_id' => User::factory(),
            'notes' => fake()->sentence(),
        ];
    }
}
