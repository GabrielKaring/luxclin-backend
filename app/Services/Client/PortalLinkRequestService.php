<?php

declare(strict_types=1);

namespace App\Services\Client;

use App\Enums\PasswordChangeOrigin;
use App\Enums\PortalLinkRequestStatus;
use App\Exceptions\ResourceConflictException;
use App\Models\PortalLinkRequest;
use App\Models\PortalRegistrationIntent;
use App\Models\User;
use App\Notifications\PortalAccessApprovedNotification;
use App\Repositories\Contracts\ClinicRepositoryInterface;
use App\Repositories\Contracts\PortalLinkRequestRepositoryInterface;
use App\Repositories\Contracts\UserRepositoryInterface;
use App\Services\Auth\PasswordAuditLog;
use App\Services\Mail\DeliverabilityGuard;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

/**
 * Pedido de vínculo do cadastro do portal com uma ficha existente: a ficha só
 * ganha e-mail e senha quando a equipe aprova.
 */
class PortalLinkRequestService
{
    private const CLIENT_ROLE = 'client';

    private const ALREADY_DECIDED = 'Este pedido já foi decidido.';

    private const RECORD_HAS_ACCESS = 'A ficha já tem acesso ao portal.';

    private const EMAIL_TAKEN = 'O e-mail deste pedido já está em uso.';

    public function __construct(
        private readonly PortalLinkRequestRepositoryInterface $requests,
        private readonly UserRepositoryInterface $users,
        private readonly ClinicRepositoryInterface $clinics,
        private readonly PermissionRegistrar $permissions,
        private readonly DeliverabilityGuard $deliverability,
        private readonly PasswordAuditLog $audit,
    ) {}

    /**
     * Guarda o cadastro do portal à espera da equipe, com a senha já em hash.
     * A ficha não muda até a aprovação.
     */
    public function open(PortalRegistrationIntent $intent, User $record, string $password): PortalLinkRequest
    {
        return $this->requests->create([
            'clinic_id' => $intent->clinic_id,
            'client_id' => $record->id,
            'name' => $intent->name,
            'email' => $intent->email,
            'phone' => $intent->phone,
            'password_hash' => $password,
            'status' => PortalLinkRequestStatus::Pending,
        ]);
    }

    public function list(PortalLinkRequestStatus $status, int $perPage): LengthAwarePaginator
    {
        return $this->requests->paginateByStatus($status, $perPage);
    }

    public function find(string $id): PortalLinkRequest
    {
        return $this->requests->find($id) ?? throw new ModelNotFoundException;
    }

    /**
     * A ficha é travada antes de tudo: duas aprovações da mesma ficha, ou uma
     * aprovação e uma confirmação do portal pelo mesmo CPF, se enfileiram, e
     * quem chega depois reconfere o pedido e a ficha já com o resultado da outra.
     *
     * @throws ResourceConflictException quando o pedido já foi decidido, a ficha deixou de aceitar vínculo ou o e-mail ganhou conta
     */
    public function approve(User $actor, PortalLinkRequest $request): PortalLinkRequest
    {
        $this->ensurePending($request);

        try {
            [$approved, $record] = DB::transaction(function () use ($actor, $request): array {
                $record = $this->users->findInClinicWithTrashedForUpdate($request->clinic_id, $request->client_id);
                $this->requests->lockAndRefresh($request);
                $this->ensurePending($request);

                if ($record === null || ! $this->acceptsLink($record)) {
                    throw new ResourceConflictException(self::RECORD_HAS_ACCESS);
                }

                $this->permissions->setPermissionsTeamId($request->clinic_id);

                $record = $this->users->markEmailVerified($this->users->update($record, [
                    'email' => $request->email,
                    'password' => $request->password_hash,
                    'phone' => $request->phone ?? $record->phone,
                ]));
                $record->assignRole(self::CLIENT_ROLE);

                $approved = $this->requests->markDecided($request, PortalLinkRequestStatus::Approved, $actor->id);
                $this->requests->rejectOtherPendingForClient($approved, $actor->id);

                return [$approved, $record];
            });
        } catch (UniqueConstraintViolationException) {
            throw new ResourceConflictException(self::EMAIL_TAKEN);
        }

        $this->audit->changed($record, PasswordChangeOrigin::PORTAL_LINK_APPROVED, $actor);

        $clinic = $this->clinics->find($approved->clinic_id);
        $this->deliverability->notifyAddress($approved->email, new PortalAccessApprovedNotification((string) $clinic?->name, $approved->email));

        return $approved;
    }

    /**
     * @throws ResourceConflictException quando o pedido já foi decidido
     */
    public function reject(User $actor, PortalLinkRequest $request): PortalLinkRequest
    {
        $this->ensurePending($request);

        return DB::transaction(function () use ($actor, $request): PortalLinkRequest {
            $this->requests->lockAndRefresh($request);
            $this->ensurePending($request);

            return $this->requests->markDecided($request, PortalLinkRequestStatus::Rejected, $actor->id);
        });
    }

    /**
     * Mesma regra da confirmação do portal: só a ficha ativa, não removida e
     * ainda sem e-mail e sem senha aceita vínculo.
     */
    public function acceptsLink(User $record): bool
    {
        return ! $record->trashed()
            && $record->is_active
            && $record->email === null
            && $record->password === null;
    }

    /**
     * @throws ResourceConflictException
     */
    private function ensurePending(PortalLinkRequest $request): void
    {
        if (! $request->isPending()) {
            throw new ResourceConflictException(self::ALREADY_DECIDED);
        }
    }
}
