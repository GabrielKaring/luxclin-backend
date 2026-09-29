<?php

declare(strict_types=1);

namespace App\Services\Professional;

use App\DTOs\Professional\ProfessionalData;
use App\Models\User;
use App\Repositories\Contracts\ProfessionalProfileRepositoryInterface;
use App\Repositories\Contracts\UserRepositoryInterface;
use App\Services\User\UserService;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

class ProfessionalService
{
    public function __construct(
        private readonly UserService $userService,
        private readonly UserRepositoryInterface $users,
        private readonly ProfessionalProfileRepositoryInterface $profiles,
    ) {}

    /**
     * Inclui inativos: o financeiro precisa resolver o nome de quem atendeu
     * no passado e desde então foi desativado.
     *
     * @return Collection<int, User>
     */
    public function list(User $actor): Collection
    {
        return $this->users->professionalsForClinic($actor->clinic_id);
    }

    public function create(User $admin, string $email, ProfessionalData $data): User
    {
        $professional = $this->userService->create(
            admin: $admin,
            name: $data->name,
            email: $email,
            role: 'professional',
            withinTransaction: fn (User $user) => $this->saveDetails($user, $data),
        );

        return $this->users->loadProfessionalListing($professional);
    }

    public function update(User $professional, ProfessionalData $data): User
    {
        DB::transaction(function () use ($professional, $data): void {
            $this->users->update($professional, ['name' => $data->name]);
            $this->saveDetails($professional, $data);
        });

        return $this->users->loadProfessionalListing($professional);
    }

    private function saveDetails(User $professional, ProfessionalData $data): void
    {
        $this->profiles->saveForUser($professional, $data->jobTitle, $data->councilRegistration);
        $this->users->syncActiveProceduresAsProfessional($professional, $data->procedureIds);
    }
}
