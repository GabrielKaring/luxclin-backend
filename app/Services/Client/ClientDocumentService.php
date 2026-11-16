<?php

declare(strict_types=1);

namespace App\Services\Client;

use App\Enums\ClientDocumentCategory;
use App\Models\ClientDocument;
use App\Models\User;
use App\Repositories\Contracts\ClientDocumentRepositoryInterface;
use App\Services\Clinical\ClinicalAccess;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ClientDocumentService
{
    private const EXTENSIONS = [
        'application/pdf' => 'pdf',
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
    ];

    private const NAME_MAX_LENGTH = 255;

    public function __construct(
        private readonly ClientDocumentRepositoryInterface $documents,
        private readonly ClinicalAccess $access,
    ) {}

    /**
     * @return Collection<int, ClientDocument>
     */
    public function list(User $actor, User $client): Collection
    {
        $this->access->ensureCanAccessClient($actor, $client);

        return $this->documents->forClient($actor->clinic_id, $client->id);
    }

    /**
     * @param  array{file: UploadedFile, category: string, name?: string|null}  $data
     *
     * @throws ValidationException
     */
    public function upload(User $actor, User $client, array $data): ClientDocument
    {
        $this->access->ensureCanAccessClient($actor, $client);

        $file = $data['file'];
        $mime = (string) $file->getMimeType();
        $extension = self::EXTENSIONS[$mime] ?? throw ValidationException::withMessages([
            'file' => ['Envie um PDF, JPEG ou PNG.'],
        ]);

        $disk = $this->disk();
        $path = Storage::disk($disk)->putFileAs(
            $this->directory($actor, $client),
            $file,
            Str::uuid()->toString().'.'.$extension,
            ['ContentType' => $mime],
        );

        try {
            return $this->documents->create([
                'clinic_id' => $actor->clinic_id,
                'client_id' => $client->id,
                'uploaded_by' => $actor->id,
                'name' => $this->displayName($data['name'] ?? null, $file),
                'category' => ClientDocumentCategory::from($data['category']),
                'disk' => $disk,
                'path' => $path,
                'mime_type' => $mime,
                'size' => $file->getSize(),
            ]);
        } catch (\Throwable $e) {
            Storage::disk($disk)->delete($path);

            throw $e;
        }
    }

    /**
     * @throws ModelNotFoundException|AuthorizationException
     */
    public function remove(User $actor, User $client, string $id): void
    {
        $this->access->ensureCanAccessClient($actor, $client);

        $document = $this->documents->findForClinic($actor->clinic_id, $id);

        if ($document === null || $document->client_id !== $client->id) {
            throw new ModelNotFoundException;
        }

        if (! $this->canDelete($actor, $document)) {
            throw new AuthorizationException('Só quem enviou ou a administração remove este documento.');
        }

        $this->documents->delete($document);

        Storage::disk($document->disk)->delete($document->path);
    }

    public function canDelete(User $actor, ClientDocument $document): bool
    {
        return $document->uploaded_by === $actor->id || $this->access->hasFullAccess($actor);
    }

    private function displayName(?string $name, UploadedFile $file): string
    {
        $chosen = $name !== null && trim($name) !== '' ? $name : basename($file->getClientOriginalName());

        return mb_substr($chosen, 0, self::NAME_MAX_LENGTH);
    }

    private function disk(): string
    {
        return (string) config('clinical.disk', 'clinical');
    }

    private function directory(User $actor, User $client): string
    {
        return "clinics/{$actor->clinic_id}/clients/{$client->id}/documents";
    }
}
