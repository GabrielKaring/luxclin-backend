<?php

declare(strict_types=1);

use App\Repositories\Contracts\TokenRepositoryInterface;
use Carbon\CarbonInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

/** @return list<string> */
function purgeTables(): array
{
    return ['oauth_access_tokens', 'oauth_refresh_tokens', 'oauth_auth_codes', 'oauth_device_codes'];
}

/** @return array<string, mixed> */
function purgeRowAttributes(string $table, string $id, ?CarbonInterface $expiresAt, bool $revoked): array
{
    $shared = ['id' => $id, 'revoked' => $revoked, 'expires_at' => $expiresAt];
    $owner = ['user_id' => (string) Str::uuid(), 'client_id' => (string) Str::uuid(), 'scopes' => '[]'];

    return match ($table) {
        'oauth_access_tokens' => [...$shared, ...$owner, 'name' => null, 'created_at' => now(), 'updated_at' => now()],
        'oauth_refresh_tokens' => [...$shared, 'access_token_id' => $id],
        'oauth_auth_codes' => [...$shared, ...$owner],
        'oauth_device_codes' => [...$shared, ...$owner, 'user_code' => substr(md5($id), 0, 8), 'user_approved_at' => null, 'last_polled_at' => null],
    };
}

function purgeSeedRow(string $table, string $id, ?CarbonInterface $expiresAt, bool $revoked = false): void
{
    DB::table($table)->insert(purgeRowAttributes($table, $id, $expiresAt, $revoked));
}

/** @return list<string> */
function purgeRemainingIds(string $table): array
{
    return DB::table($table)->pluck('id')->map(fn (string $id): string => rtrim($id))->sort()->values()->all();
}

/** @return list<string> */
function purgeIndexedColumns(string $table): array
{
    return collect(Schema::getIndexes($table))
        ->flatMap(fn (array $index): array => $index['columns'])
        ->all();
}

beforeEach(function (): void {
    $this->freezeTime();
    $this->tokens = app(TokenRepositoryInterface::class);
    $this->cutoff = now()->subWeek();
    $this->beforeCutoff = now()->subWeek()->subDay();
    $this->afterCutoff = now()->subWeek()->addDay();
});

describe('seleção do que é expurgado', function (): void {
    it('apaga em cada tabela do OAuth apenas o que venceu antes do corte', function (): void {
        foreach (purgeTables() as $table) {
            purgeSeedRow($table, "vencido-{$table}", $this->beforeCutoff);
            purgeSeedRow($table, "retido-{$table}", $this->afterCutoff);
        }

        $this->tokens->purgeExpiredBefore($this->cutoff);

        foreach (purgeTables() as $table) {
            expect(purgeRemainingIds($table))->toBe(["retido-{$table}"]);
        }
    });

    it('preserva em cada tabela do OAuth a linha sem vencimento', function (): void {
        foreach (purgeTables() as $table) {
            purgeSeedRow($table, "perpetuo-{$table}", null);
            purgeSeedRow($table, "vencido-{$table}", $this->beforeCutoff);
        }

        $this->tokens->purgeExpiredBefore($this->cutoff);

        foreach (purgeTables() as $table) {
            expect(purgeRemainingIds($table))->toBe(["perpetuo-{$table}"]);
        }
    });

    it('não apaga as rotações de refresh token junto com os tokens vencidos', function (): void {
        purgeSeedRow('oauth_refresh_tokens', 'refresh-vencido', $this->beforeCutoff);

        DB::table('oauth_refresh_token_rotations')->insert([
            'refresh_token_id' => 'refresh-vencido',
            'family_id' => (string) Str::uuid(),
            'access_token_id' => 'refresh-vencido',
            'rotated_at' => now()->subMonth(),
        ]);

        $this->tokens->purgeExpiredBefore($this->cutoff);

        expect(purgeRemainingIds('oauth_refresh_tokens'))->toBe([])
            ->and(DB::table('oauth_refresh_token_rotations')->count())->toBe(1);
    });
});

describe('revogação não decide o expurgo', function (): void {
    it('preserva o par revogado cuja validade ainda não venceu', function (): void {
        purgeSeedRow('oauth_access_tokens', 'access-revogado-vivo', now()->addHour(), revoked: true);
        purgeSeedRow('oauth_refresh_tokens', 'refresh-revogado-vivo', now()->addDays(7), revoked: true);

        $this->tokens->purgeExpiredBefore($this->cutoff);

        expect(purgeRemainingIds('oauth_access_tokens'))->toBe(['access-revogado-vivo'])
            ->and(purgeRemainingIds('oauth_refresh_tokens'))->toBe(['refresh-revogado-vivo']);
    });

    it('apaga o par revogado que já venceu antes do corte', function (): void {
        purgeSeedRow('oauth_access_tokens', 'access-revogado-vencido', $this->beforeCutoff, revoked: true);
        purgeSeedRow('oauth_refresh_tokens', 'refresh-revogado-vencido', $this->beforeCutoff, revoked: true);

        $this->tokens->purgeExpiredBefore($this->cutoff);

        expect(purgeRemainingIds('oauth_access_tokens'))->toBe([])
            ->and(purgeRemainingIds('oauth_refresh_tokens'))->toBe([]);
    });
});

describe('trabalho limitado por chamada', function (): void {
    it('deixa para a execução seguinte o que passar do teto de cinco mil linhas', function (): void {
        $rows = collect(range(1, 5001))->map(fn (int $index): array => purgeRowAttributes(
            'oauth_refresh_tokens',
            sprintf('refresh-%05d', $index),
            $this->beforeCutoff,
            false
        ));

        $rows->chunk(1000)->each(fn ($chunk) => DB::table('oauth_refresh_tokens')->insert($chunk->all()));

        $this->tokens->purgeExpiredBefore($this->cutoff);

        expect(DB::table('oauth_refresh_tokens')->count())->toBe(1);

        $this->tokens->purgeExpiredBefore($this->cutoff);

        expect(DB::table('oauth_refresh_tokens')->count())->toBe(0);
    });

    it('não relê a tabela depois de um lote que voltou incompleto', function (): void {
        foreach (range(1, 3) as $index) {
            purgeSeedRow('oauth_access_tokens', "access-{$index}", $this->beforeCutoff);
        }

        DB::enableQueryLog();

        $this->tokens->purgeExpiredBefore($this->cutoff);

        $reads = collect(DB::getQueryLog())
            ->filter(fn (array $query): bool => str_starts_with($query['query'], 'select')
                && str_contains($query['query'], 'oauth_access_tokens'))
            ->count();

        expect($reads)->toBe(1)
            ->and(DB::table('oauth_access_tokens')->count())->toBe(0);
    });
});

describe('índice de expires_at nas tabelas do OAuth', function (): void {
    it('indexa expires_at nas quatro tabelas varridas pelo expurgo', function (): void {
        foreach (purgeTables() as $table) {
            expect(purgeIndexedColumns($table))->toContain('expires_at');
        }
    });

    it('remove os índices de expires_at ao reverter a migration', function (): void {
        $migration = require database_path('migrations/2026_09_02_000001_add_expires_at_index_to_oauth_tables.php');

        $migration->down();

        foreach (purgeTables() as $table) {
            expect(purgeIndexedColumns($table))->not->toContain('expires_at');
        }
    });
});
