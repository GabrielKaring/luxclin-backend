<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\ClinicalRecordPhotoType;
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

    /** @var array<string, ClinicalRecord> */
    private array $records = [];

    public function definition(): array
    {
        $uuid = Str::uuid()->toString();

        return [
            'clinical_record_id' => ClinicalRecord::factory(),
            'clinic_id' => fn (array $attributes) => $this->record($attributes)->clinic_id,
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
        $record = $this->record($attributes);

        return "clinics/{$record->clinic_id}/clients/{$record->client_id}/photos/{$record->id}";
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function record(array $attributes): ClinicalRecord
    {
        $id = $attributes['clinical_record_id'];

        return $this->records[$id] ??= ClinicalRecord::query()
            ->withoutGlobalScope('tenant')
            ->findOrFail($id);
    }
}
