<?php

declare(strict_types=1);

namespace App\Services\Professional;

use App\DTOs\Professional\ProfessionalData;
use App\Enums\ClinicRole;
use App\Models\User;
use App\Repositories\Contracts\ProfessionalProfileRepositoryInterface;
use App\Repositories\Contracts\UserRepositoryInterface;
use App\Services\User\UserService;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ProfessionalService
{
    public const JOB_TITLE_REQUIRED_MESSAGE = 'A função é obrigatória.';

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

    public function create(User $admin, string $email, ClinicRole $role, ProfessionalData $data): User
    {
        $professional = $this->userService->create(
            admin: $admin,
            name: $data->name,
            email: $email,
            role: $role->value,
            withinTransaction: fn (User $user) => $this->saveDetails($user, $data),
        );

        return $this->users->loadProfessionalListing($professional);
    }

    public function updateAttendingMember(User $admin, User $member, string $name, ClinicRole $role, bool $isActive, ?ProfessionalData $data): User
    {
        return $this->userService->update(
            admin: $admin,
            user: $member,
            name: $name,
            role: $role->value,
            isActive: $isActive,
            withinTransaction: function (User $member) use ($data): void {
                if ($this->profiles->existsForUser($member)) {
                    return;
                }

                if ($data === null) {
                    throw ValidationException::withMessages(['job_title' => self::JOB_TITLE_REQUIRED_MESSAGE]);
                }

                $this->saveDetails($member, $data);
            },
        );
    }

    /**
     * @param  bool|null  $isActive  null mantém o status atual
     */
    public function update(User $professional, ProfessionalData $data, ?bool $isActive): ProfessionalUpdate
    {
        $flagged = DB::transaction(function () use ($professional, $data, $isActive): ?int {
            $flagged = null;

            if ($isActive === null) {
                $this->users->update($professional, ['name' => $data->name]);
            } else {
                $flagged = $this->userService->updateWithActivation($professional, ['name' => $data->name], $isActive);
            }

            $this->saveDetails($professional, $data);

            return $flagged;
        });

        return new ProfessionalUpdate($this->users->loadProfessionalListing($professional), $flagged);
    }

    public function changeActivation(User $professional, bool $isActive): ProfessionalUpdate
    {
        $flagged = DB::transaction(
            fn (): ?int => $this->userService->updateWithActivation($professional, [], $isActive)
        );

        return new ProfessionalUpdate($this->users->loadProfessionalListing($professional), $flagged);
    }

    private function saveDetails(User $professional, ProfessionalData $data): void
    {
        $this->profiles->saveForUser($professional, $data->jobTitle, $data->councilRegistration);
        $this->users->syncActiveProceduresAsProfessional($professional, $data->procedureIds);
    }
}
