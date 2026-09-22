<?php

declare(strict_types=1);

namespace App\Services\Client;

use App\Enums\ClientAlertType;
use App\Models\ClientAlert;
use App\Models\User;
use App\Repositories\Contracts\ClientAlertRepositoryInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;

class ClientAlertService
{
    public function __construct(
        private readonly ClientAlertRepositoryInterface $alerts,
        private readonly ClientService $clients,
    ) {}

    /**
     * @return Collection<int, ClientAlert>
     */
    public function list(User $actor, User $client): Collection
    {
        $this->clients->find($actor, $client);

        return $this->alerts->forClient($actor->clinic_id, $client->id);
    }

    public function add(User $actor, User $client, array $data): ClientAlert
    {
        $this->clients->find($actor, $client);

        return $this->alerts->create([
            'clinic_id' => $actor->clinic_id,
            'client_id' => $client->id,
            'type' => ClientAlertType::from($data['type']),
            'description' => $data['description'],
        ]);
    }

    public function change(User $actor, User $client, string $id, array $data): ClientAlert
    {
        $this->clients->find($actor, $client);

        $alert = $this->findOfClient($actor, $client, $id);

        return $this->alerts->update($alert, [
            'type' => ClientAlertType::from($data['type']),
            'description' => $data['description'],
        ]);
    }

    /**
     * @throws ModelNotFoundException
     */
    public function remove(User $actor, User $client, string $id): void
    {
        $this->clients->find($actor, $client);

        $this->alerts->delete($this->findOfClient($actor, $client, $id));
    }

    /**
     * @throws ModelNotFoundException
     */
    private function findOfClient(User $actor, User $client, string $id): ClientAlert
    {
        $alert = $this->alerts->findForClinic($actor->clinic_id, $id);

        if ($alert === null || $alert->client_id !== $client->id) {
            throw new ModelNotFoundException;
        }

        return $alert;
    }
}
