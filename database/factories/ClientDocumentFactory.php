<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\ClientDocumentCategory;
use App\Models\ClientDocument;
use App\Models\Clinic;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<ClientDocument>
 */
class ClientDocumentFactory extends Factory
{
    protected $model = ClientDocument::class;

    public function definition(): array
    {
        return [
            'clinic_id' => Clinic::factory(),
            'client_id' => fn (array $attributes): string => User::factory()
                ->create(['clinic_id' => $attributes['clinic_id']])
                ->id,
            'name' => 'Termo de consentimento.pdf',
            'category' => ClientDocumentCategory::Consent,
            'disk' => (string) config('clinical.disk', 'clinical'),
            'path' => fn (array $attributes): string => "clinics/{$attributes['clinic_id']}/clients/{$attributes['client_id']}/documents/".Str::uuid()->toString().'.pdf',
            'mime_type' => 'application/pdf',
            'size' => 1024,
        ];
    }
}
