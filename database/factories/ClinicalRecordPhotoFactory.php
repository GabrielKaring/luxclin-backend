<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\ClinicalRecordPhotoType;
use App\Models\Clinic;
use App\Models\ClinicalRecord;
use App\Models\ClinicalRecordPhoto;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<ClinicalRecordPhoto>
 */
class ClinicalRecordPhotoFactory extends Factory
{
    protected $model = ClinicalRecordPhoto::class;

    public function definition(): array
    {
        $uuid = Str::uuid()->toString();

        return [
            'clinic_id' => Clinic::factory(),
            'clinical_record_id' => ClinicalRecord::factory(),
            'type' => fake()->randomElement(ClinicalRecordPhotoType::cases()),
            'disk' => 'local',
            'path' => fn (array $attributes) => $this->directory($attributes)."/{$uuid}.jpg",
            'thumbnail_path' => fn (array $attributes) => $this->directory($attributes)."/thumb_{$uuid}.jpg",
            'original_name' => 'foto.jpg',
            'mime_type' => 'image/jpeg',
            'size' => fake()->numberBetween(50_000, 2_000_000),
        ];
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function directory(array $attributes): string
    {
        $record = ClinicalRecord::query()
            ->withoutGlobalScope('tenant')
            ->findOrFail($attributes['clinical_record_id']);

        return "clinics/{$record->clinic_id}/clients/{$record->client_id}/photos/{$record->id}";
    }
}
