<?php

declare(strict_types=1);

namespace App\Http\Requests\Clinical;

use App\Models\ClinicalRecordPhoto;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StorePhotosRequest extends FormRequest
{
    /**
     * Tetos rígidos de upload. Garantem um limite de tamanho seguro
     * independentemente de como o config estiver definido, evitando
     * requisições excessivamente grandes (DoS) e image bombs.
     */
    private const HARD_MAX_PHOTOS = 20;

    private const HARD_MAX_SIZE_KB = 10240;      // 10 MB por arquivo

    private const HARD_MAX_DIMENSION = 8000;     // px

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $maxPhotos = min((int) config('clinical.max_photos_per_request', 10), self::HARD_MAX_PHOTOS);
        $maxSizeKb = min((int) config('clinical.max_photo_size_kb', 5120), self::HARD_MAX_SIZE_KB);
        $maxDimension = min((int) config('clinical.max_photo_dimension', 4000), self::HARD_MAX_DIMENSION);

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
