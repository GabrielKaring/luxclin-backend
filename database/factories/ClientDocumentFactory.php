<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\ClientDocumentCategory;
use App\Models\ClientDocument;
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
            'name' => 'Termo de consentimento.pdf',
            'category' => ClientDocumentCategory::Consent,
            'disk' => (string) config('clinical.disk', 'clinical'),
            'path' => 'client-documents/'.Str::uuid()->toString().'/'.Str::uuid()->toString().'.pdf',
            'mime_type' => 'application/pdf',
            'size' => 1024,
        ];
    }
}
