<?php

declare(strict_types=1);

namespace App\DTOs\Portal;

use App\Enums\AppointmentStatus;
use App\Enums\ClientAppointmentScope;
use App\Http\Requests\Portal\PortalIndexAppointmentRequest;

final readonly class ClientAppointmentFilters
{
    public const DEFAULT_PER_PAGE = 15;

    public function __construct(
        public ?ClientAppointmentScope $scope = null,
        public ?AppointmentStatus $status = null,
        public ?string $procedureId = null,
        public int $perPage = self::DEFAULT_PER_PAGE,
    ) {}

    public static function fromRequest(PortalIndexAppointmentRequest $request): self
    {
        $scope = $request->validated('scope');
        $status = $request->validated('status');

        return new self(
            scope: $scope === null ? null : ClientAppointmentScope::from($scope),
            status: $status === null ? null : AppointmentStatus::from($status),
            procedureId: $request->validated('procedure_id'),
            perPage: (int) ($request->validated('per_page') ?? self::DEFAULT_PER_PAGE),
        );
    }
}
