<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

return new class extends Migration
{
    private const RETIRED = [
        'luxclin-essencial-mensal-v1',
        'luxclin-essencial-anual-v1',
        'luxclin-profissional-mensal-v1',
        'luxclin-profissional-anual-v1',
        'luxclin-essencial-mensal-fundadora-v1',
        'luxclin-essencial-anual-fundadora-v1',
        'luxclin-profissional-mensal-fundadora-v1',
        'luxclin-profissional-anual-fundadora-v1',
    ];

    private const PRICES = [
        ['luxclin-essencial-mensal-v2', 'essencial', 'monthly', 12700, false],
        ['luxclin-essencial-anual-v2', 'essencial', 'annual', 127200, false],
        ['luxclin-profissional-mensal-v2', 'profissional', 'monthly', 17700, false],
        ['luxclin-profissional-anual-v2', 'profissional', 'annual', 177600, false],
        ['luxclin-essencial-mensal-fundadora-v2', 'essencial', 'monthly', 6350, true],
        ['luxclin-essencial-anual-fundadora-v2', 'essencial', 'annual', 63600, true],
        ['luxclin-profissional-mensal-fundadora-v2', 'profissional', 'monthly', 8850, true],
        ['luxclin-profissional-anual-fundadora-v2', 'profissional', 'annual', 88800, true],
        ['luxclin-premium-mensal-v1', 'premium', 'monthly', 49700, false],
        ['luxclin-premium-anual-v1', 'premium', 'annual', 496800, false],
    ];

    private const PRICE_REFERENCES = [
        ['clinic_subscriptions', 'billing_price_id'],
        ['clinic_subscriptions', 'gateway_plan_change_price_id'],
        ['billing_checkouts', 'billing_price_id'],
        ['billing_payments', 'billing_price_id'],
    ];

    public function up(): void
    {
        if (! $this->hasRetiredCatalog()) {
            return;
        }

        $now = now();

        DB::table('billing_prices')->upsert(array_map(
            fn (array $price): array => [
                'id' => (string) Str::uuid7(),
                'external_id' => $price[0],
                'plan' => $price[1],
                'interval' => $price[2],
                'amount_cents' => $price[3],
                'founder' => $price[4],
                'active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            self::PRICES,
        ), ['external_id'], ['active', 'updated_at']);

        DB::table('billing_prices')
            ->whereIn('external_id', self::RETIRED)
            ->update(['active' => false, 'updated_at' => $now]);
    }

    public function down(): void
    {
        if (! $this->hasRetiredCatalog()) {
            return;
        }

        $now = now();
        $current = DB::table('billing_prices')->whereIn('external_id', array_column(self::PRICES, 0));
        $unused = $current->clone();

        foreach (self::PRICE_REFERENCES as [$table, $column]) {
            $unused->whereNotExists(fn (Builder $reference) => $reference
                ->select(DB::raw(1))
                ->from($table)
                ->whereColumn("{$table}.{$column}", 'billing_prices.id'));
        }

        $unused->delete();
        $current->update(['active' => false, 'updated_at' => $now]);

        DB::table('billing_prices')
            ->whereIn('external_id', self::RETIRED)
            ->update(['active' => true, 'updated_at' => $now]);
    }

    private function hasRetiredCatalog(): bool
    {
        return DB::table('billing_prices')->whereIn('external_id', self::RETIRED)->exists();
    }
};
