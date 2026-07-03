<?php

declare(strict_types=1);

namespace App\Http\Requests\Clinical;

use App\Models\ClinicalRecordPhoto;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StorePhotosRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $maxPhotos = (int) config('clinical.max_photos_per_request', 10);
        $maxSizeKb = (int) config('clinical.max_photo_size_kb', 5120);
        $maxDimension = (int) config('clinical.max_photo_dimension', 4000);

        return [
            'type' => ['required', Rule::in([ClinicalRecordPhoto::TYPE_BEFORE, ClinicalRecordPhoto::TYPE_AFTER])],
            'photos' => ['required', 'array', 'min:1', "max:{$maxPhotos}"],
            'photos.*' => [
                'file',
                'image',
                'mimes:jpeg,png',
                "max:{$maxSizeKb}",
                "dimensions:max_width={$maxDimension},max_height={$maxDimension}",
            ],
        ];
    }

    public function bodyParameters(): array
    {
        return [
            'type' => ['description' => 'Momento da foto: before ou after.', 'example' => 'before'],
            'photos' => ['description' => 'Imagens JPEG/PNG (máx. 10, 5MB cada).'],
        ];
    }
}
