<?php

declare(strict_types=1);

namespace App\Http\Requests\Clinical;

use App\Enums\ClinicalRecordPhotoType;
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

    private const HARD_MAX_DIMENSION = 8000;     // px

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $maxPhotos = $this->maxPhotos();
        $maxDimension = $this->maxDimension();

        return [
            'type' => ['required', Rule::enum(ClinicalRecordPhotoType::class)],
            'photos' => ['required', 'array', 'min:1', "max:{$maxPhotos}"],
            'photos.*' => [
                'file',
                'image',
                'mimes:jpeg,png',
                'max:5120',
                "dimensions:max_width={$maxDimension},max_height={$maxDimension}",
            ],
        ];
    }

    public function messages(): array
    {
        $notImage = 'A foto precisa ser JPEG ou PNG.';

        return [
            'photos.required' => 'Escolha ao menos uma foto.',
            'photos.min' => 'Escolha ao menos uma foto.',
            'photos.max' => "Envie no máximo {$this->maxPhotos()} fotos por vez.",
            'photos.*.uploaded' => 'Não foi possível receber a foto. Tente de novo.',
            'photos.*.file' => $notImage,
            'photos.*.image' => $notImage,
            'photos.*.mimes' => $notImage,
            'photos.*.max' => 'A foto passa de 5 MB.',
            'photos.*.dimensions' => "A foto passa de {$this->maxDimension()} px de lado.",
        ];
    }

    public function bodyParameters(): array
    {
        return [
            'type' => ['description' => 'Momento da foto: before ou after.', 'example' => 'before'],
            'photos' => ['description' => 'Imagens JPEG/PNG (máx. 10, 5MB cada).'],
        ];
    }

    private function maxPhotos(): int
    {
        return min((int) config('clinical.max_photos_per_request', 10), self::HARD_MAX_PHOTOS);
    }

    private function maxDimension(): int
    {
        return min((int) config('clinical.max_photo_dimension', 4000), self::HARD_MAX_DIMENSION);
    }
}
