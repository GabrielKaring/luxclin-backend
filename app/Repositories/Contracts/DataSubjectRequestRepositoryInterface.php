<?php

declare(strict_types=1);

namespace App\Repositories\Contracts;

use App\Models\DataSubjectRequest;

interface DataSubjectRequestRepositoryInterface
{
    public function create(array $data): DataSubjectRequest;
}
