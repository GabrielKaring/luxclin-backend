<?php

declare(strict_types=1);

namespace App\DTOs\Professional;

use Illuminate\Foundation\Http\FormRequest;

readonly class ProfessionalData
{
    /**
     * @param  list<string>  $procedureIds
     */
    public function __construct(
        public string $name,
        public string $jobTitle,
        public ?string $councilRegistration,
        public array $procedureIds,
    ) {}

    public static function fromRequest(FormRequest $request): self
    {
        return new self(
            name: $request->validated('name'),
            jobTitle: $request->validated('job_title'),
            councilRegistration: $request->validated('council_registration'),
            procedureIds: $request->validated('procedure_ids') ?? [],
        );
    }
}
