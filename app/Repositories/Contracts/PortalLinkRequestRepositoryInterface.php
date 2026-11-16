<?php

declare(strict_types=1);

namespace App\Repositories\Contracts;

use App\Enums\PortalLinkRequestStatus;
use App\Models\PortalLinkRequest;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

interface PortalLinkRequestRepositoryInterface
{
    public function create(array $data): PortalLinkRequest;

    /**
     * Pedidos da clínica no status pedido, do mais antigo para o mais recente.
     */
    public function paginateByStatus(PortalLinkRequestStatus $status, int $perPage): LengthAwarePaginator;

    public function find(string $id): ?PortalLinkRequest;

    /**
     * Trava a linha até o fim da transação e recarrega o pedido com o estado que ela tem agora.
     */
    public function lockAndRefresh(PortalLinkRequest $request): void;

    public function markDecided(PortalLinkRequest $request, PortalLinkRequestStatus $status, string $decidedBy): PortalLinkRequest;

    public function rejectOtherPendingForClient(PortalLinkRequest $approved, string $decidedBy): void;

    public function deleteForClient(string $clientId): void;
}
