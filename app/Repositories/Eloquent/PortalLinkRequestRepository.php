<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\Enums\PortalLinkRequestStatus;
use App\Models\PortalLinkRequest;
use App\Repositories\Contracts\PortalLinkRequestRepositoryInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

class PortalLinkRequestRepository implements PortalLinkRequestRepositoryInterface
{
    public function create(array $data): PortalLinkRequest
    {
        return PortalLinkRequest::create($data);
    }

    public function paginateByStatus(PortalLinkRequestStatus $status, int $perPage): LengthAwarePaginator
    {
        return PortalLinkRequest::query()
            ->with(['client', 'decidedBy'])
            ->where('status', $status)
            ->orderBy('created_at')
            ->orderBy('id')
            ->paginate($perPage);
    }

    public function find(string $id): ?PortalLinkRequest
    {
        return PortalLinkRequest::query()->find($id);
    }

    public function lockAndRefresh(PortalLinkRequest $request): void
    {
        PortalLinkRequest::query()->whereKey($request->id)->lockForUpdate()->first(['id']);

        $request->refresh();
    }

    public function markDecided(PortalLinkRequest $request, PortalLinkRequestStatus $status, string $decidedBy): PortalLinkRequest
    {
        $this->decide($request, $status, $decidedBy);

        return $request->load(['client', 'decidedBy']);
    }

    public function rejectOtherPendingForClient(PortalLinkRequest $approved, string $decidedBy): void
    {
        PortalLinkRequest::query()
            ->where('client_id', $approved->client_id)
            ->whereKeyNot($approved->id)
            ->where('status', PortalLinkRequestStatus::Pending)
            ->lockForUpdate()
            ->get()
            ->each(fn (PortalLinkRequest $other) => $this->decide($other, PortalLinkRequestStatus::Rejected, $decidedBy));
    }

    public function deleteForClient(string $clientId): void
    {
        PortalLinkRequest::query()->where('client_id', $clientId)->get()->each->delete();
    }

    private function decide(PortalLinkRequest $request, PortalLinkRequestStatus $status, string $decidedBy): void
    {
        $request->update([
            'status' => $status,
            'decided_by' => $decidedBy,
            'decided_at' => now(),
            'password_hash' => null,
        ]);
    }
}
