<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\Enums\ClientImportRowStatus;
use App\Models\ClientImportRow;
use App\Repositories\Contracts\ClientImportRowRepositoryInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\LazyCollection;

class ClientImportRowRepository implements ClientImportRowRepositoryInterface
{
    private const JSON_COLUMNS = ['values', 'payload', 'errors', 'warnings'];

    private const UPDATED_ON_REPLAY = ['values', 'cpf', 'payload', 'status', 'errors', 'warnings', 'updated_at'];

    public function upsert(array $rows): void
    {
        if ($rows === []) {
            return;
        }

        ClientImportRow::query()->upsert(
            array_map($this->encode(...), $rows),
            ['client_import_id', 'line'],
            self::UPDATED_ON_REPLAY,
        );
    }

    public function firstLinesByCpf(string $importId, array $cpfs, int $beforeLine): array
    {
        if ($cpfs === []) {
            return [];
        }

        return ClientImportRow::query()
            ->where('client_import_id', $importId)
            ->whereIn('cpf', $cpfs)
            ->where('line', '<', $beforeLine)
            ->groupBy('cpf')
            ->selectRaw('cpf, min(line) as first_line')
            ->pluck('first_line', 'cpf')
            ->map(static fn (mixed $line): int => (int) $line)
            ->all();
    }

    public function firstValidLinesByEmail(string $importId, array $emails, int $beforeLine): array
    {
        if ($emails === []) {
            return [];
        }

        return ClientImportRow::query()
            ->where('client_import_id', $importId)
            ->where('status', ClientImportRowStatus::Valid)
            ->whereIn('payload->email', $emails)
            ->where('line', '<', $beforeLine)
            ->groupByRaw("payload->>'email'")
            ->selectRaw("payload->>'email' as email, min(line) as first_line")
            ->pluck('first_line', 'email')
            ->map(static fn (mixed $line): int => (int) $line)
            ->all();
    }

    public function countByStatus(string $importId): array
    {
        return ClientImportRow::query()
            ->where('client_import_id', $importId)
            ->groupBy('status')
            ->selectRaw('status, count(*) as total')
            ->pluck('total', 'status')
            ->map(static fn (mixed $total): int => (int) $total)
            ->all();
    }

    public function paginate(string $importId, ?ClientImportRowStatus $status, int $perPage): LengthAwarePaginator
    {
        return ClientImportRow::query()
            ->where('client_import_id', $importId)
            ->when($status, static fn (Builder $query, ClientImportRowStatus $status): Builder => $query->where('status', $status))
            ->orderBy('line')
            ->paginate($perPage);
    }

    public function hasValid(string $importId): bool
    {
        return ClientImportRow::query()
            ->where('client_import_id', $importId)
            ->where('status', ClientImportRowStatus::Valid)
            ->exists();
    }

    public function nextValid(string $importId, int $limit): Collection
    {
        return ClientImportRow::query()
            ->where('client_import_id', $importId)
            ->where('status', ClientImportRowStatus::Valid)
            ->orderBy('line')
            ->limit($limit)
            ->get();
    }

    public function update(ClientImportRow $row, array $data): void
    {
        $row->update($data);
    }

    public function rejectedOf(string $importId): LazyCollection
    {
        return ClientImportRow::query()
            ->where('client_import_id', $importId)
            ->where('status', ClientImportRowStatus::Rejected)
            ->orderBy('line')
            ->lazy();
    }

    public function deleteOf(string $importId): void
    {
        ClientImportRow::query()
            ->where('client_import_id', $importId)
            ->delete();
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function encode(array $row): array
    {
        foreach (self::JSON_COLUMNS as $column) {
            $row[$column] = json_encode($row[$column], JSON_THROW_ON_ERROR);
        }

        $row['status'] = $row['status']->value;

        return $row;
    }
}
