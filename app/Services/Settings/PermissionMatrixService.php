<?php

declare(strict_types=1);

namespace App\Services\Settings;

use App\Enums\ClinicRole;
use App\Enums\PermissionModule;
use App\Enums\PermissionName;
use App\Enums\PlanCode;
use App\Models\User;
use App\Repositories\Contracts\ClinicRepositoryInterface;
use App\Repositories\Contracts\PermissionAuditRepositoryInterface;
use App\Repositories\Contracts\RoleRepositoryInterface;
use App\Services\Billing\EntitlementService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PermissionMatrixService
{
    public function __construct(
        private readonly RoleRepositoryInterface $roles,
        private readonly ClinicRepositoryInterface $clinics,
        private readonly PermissionAuditRepositoryInterface $audit,
        private readonly EntitlementService $entitlements,
    ) {}

    /**
     * Os módulos da matriz com a disponibilidade no plano da clínica, e os quatro papéis de equipe da clínica
     * do ator, na ordem de `ClinicRole`.
     *
     * @throws ModelNotFoundException
     */
    public function show(User $actor): PermissionMatrix
    {
        $clinic = $this->clinics->find($actor->clinic_id) ?? throw new ModelNotFoundException;
        $available = $this->entitlements->modulesOf($clinic);
        $clinicRoles = $this->roles->clinicRoles($clinic->id);

        return new PermissionMatrix(
            array_map(
                fn (PermissionModule $module): MatrixModule => new MatrixModule($module, $this->requiredPlanFor($module, $available)),
                PermissionModule::matrix(),
            ),
            array_map(
                fn (ClinicRole $role): RolePermissions => new RolePermissions(
                    $role,
                    array_values(array_filter(
                        $this->roles->permissionsOf($clinicRoles->get($role->value) ?? throw new ModelNotFoundException),
                        fn (PermissionName $permission): bool => $permission->inMatrix(),
                    )),
                ),
                ClinicRole::cases(),
            ),
        );
    }

    /**
     * Substitui o conjunto de permissões do papel na clínica do ator e registra uma entrada de trilha por
     * permissão concedida ou revogada, na mesma transação da troca.
     *
     * @param  list<PermissionName>  $permissions
     *
     * @throws AuthorizationException
     * @throws ModelNotFoundException
     * @throws ValidationException
     */
    public function update(User $actor, ClinicRole $role, array $permissions): RolePermissions
    {
        if (! $role->isEditable()) {
            throw new AuthorizationException('O papel owner tem todas as permissões e não pode ser editado.');
        }

        $clinic = $this->clinics->find($actor->clinic_id) ?? throw new ModelNotFoundException;
        $available = $this->entitlements->modulesOf($clinic);

        return DB::transaction(function () use ($actor, $clinic, $role, $permissions, $available): RolePermissions {
            $roleModel = $this->roles->lockClinicRole($clinic->id, $role) ?? throw new ModelNotFoundException;
            $before = $this->roles->permissionsOf($roleModel);
            $after = $this->keepingModulesOutOfPlan($permissions, $before, $available);
            $this->ensureActorHoldsChanged($actor, $permissions, $before, $after);

            $this->roles->syncPermissions($roleModel, $after);

            foreach ($this->changes($before, $after) as [$permission, $granted]) {
                $this->audit->recordRolePermissionChange($clinic, $actor, $role, $permission, $granted);
            }

            return new RolePermissions($role, $this->roles->permissionsOf($roleModel));
        });
    }

    private function requiredPlanFor(PermissionModule $module, array $available): ?PlanCode
    {
        foreach ($module->matrixPermissions() as $permission) {
            if (! $permission->isCoveredBy($available)) {
                return $permission->planModule()->requiredPlan();
            }
        }

        return null;
    }

    // Módulo fora do plano fica congelado no papel: não se concede, e o que já estava concedido continua
    // gravado, mesmo ausente do pedido, para valer de novo quando o plano voltar a incluir o módulo.
    private function keepingModulesOutOfPlan(array $requested, array $before, array $available): array
    {
        $refused = [];

        foreach ($requested as $index => $permission) {
            if (! $permission->isCoveredBy($available) && ! in_array($permission, $before, true)) {
                $refused["permissions.{$index}"] = ['A permissão informada é de um módulo que não faz parte do plano da clínica.'];
            }
        }

        if ($refused !== []) {
            throw ValidationException::withMessages($refused);
        }

        $frozen = array_filter(
            $before,
            fn (PermissionName $permission): bool => ! $permission->isCoveredBy($available) && ! in_array($permission, $requested, true),
        );

        return [...$requested, ...array_values($frozen)];
    }

    // Quem edita só concede ou revoga o que ele mesmo tem; manter no papel o que ele não tem é permitido.
    private function ensureActorHoldsChanged(User $actor, array $requested, array $before, array $after): void
    {
        $refused = [];

        foreach ($requested as $index => $permission) {
            if (! in_array($permission, $before, true) && ! $actor->can($permission->value)) {
                $refused["permissions.{$index}"] = ['Só é possível conceder uma permissão que você também tem.'];
            }
        }

        foreach ($before as $permission) {
            if (! in_array($permission, $after, true) && ! $actor->can($permission->value)) {
                $refused['permissions'] = ['Só é possível revogar uma permissão que você também tem.'];
            }
        }

        if ($refused !== []) {
            throw ValidationException::withMessages($refused);
        }
    }

    /**
     * @param  list<PermissionName>  $before
     * @param  list<PermissionName>  $after
     * @return list<array{PermissionName, bool}>
     */
    private function changes(array $before, array $after): array
    {
        $changes = [];

        foreach (PermissionName::cases() as $permission) {
            $had = in_array($permission, $before, true);
            $has = in_array($permission, $after, true);

            if ($had !== $has) {
                $changes[] = [$permission, $has];
            }
        }

        return $changes;
    }
}
