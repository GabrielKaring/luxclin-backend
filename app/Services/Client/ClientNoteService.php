<?php

declare(strict_types=1);

namespace App\Services\Client;

use App\Models\ClientNote;
use App\Models\User;
use App\Repositories\Contracts\ClientNoteRepositoryInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;

class ClientNoteService
{
    private const FULL_ACCESS_ROLES = ['admin', 'owner'];

    public function __construct(
        private readonly ClientNoteRepositoryInterface $notes,
        private readonly ClientService $clients,
    ) {}

    /**
     * @return Collection<int, ClientNote>
     */
    public function list(User $actor, User $client): Collection
    {
        $this->clients->find($actor, $client);

        return $this->notes->forClient($actor->clinic_id, $client->id);
    }

    public function add(User $actor, User $client, array $data): ClientNote
    {
        $this->clients->find($actor, $client);

        return $this->notes->create([
            'clinic_id' => $actor->clinic_id,
            'client_id' => $client->id,
            'author_id' => $actor->id,
            'content' => $data['content'],
        ]);
    }

    /**
     * @throws ModelNotFoundException|AuthorizationException
     */
    public function change(User $actor, User $client, string $id, array $data): ClientNote
    {
        $this->clients->find($actor, $client);

        $note = $this->findEditable($actor, $client, $id);

        return $this->notes->update($note, ['content' => $data['content']]);
    }

    /**
     * @throws ModelNotFoundException|AuthorizationException
     */
    public function remove(User $actor, User $client, string $id): void
    {
        $this->clients->find($actor, $client);

        $this->notes->delete($this->findEditable($actor, $client, $id));
    }

    public function canEdit(User $actor, ClientNote $note): bool
    {
        return $note->author_id === $actor->id || $actor->hasAnyRole(self::FULL_ACCESS_ROLES);
    }

    /**
     * @throws ModelNotFoundException|AuthorizationException
     */
    private function findEditable(User $actor, User $client, string $id): ClientNote
    {
        $note = $this->notes->findForClinic($actor->clinic_id, $id);

        if ($note === null || $note->client_id !== $client->id) {
            throw new ModelNotFoundException;
        }

        if (! $this->canEdit($actor, $note)) {
            throw new AuthorizationException('Só o autor ou a administração altera esta anotação.');
        }

        return $note;
    }
}
