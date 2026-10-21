<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Database\Seeders\DemoAgendaSeeder;
use Database\Seeders\TestUsersSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

function seededProfileCountByEmail(): array
{
    return DB::table('users')
        ->leftJoin('professional_profiles', function ($join): void {
            $join->on('professional_profiles.user_id', '=', 'users.id')
                ->whereColumn('professional_profiles.clinic_id', 'users.clinic_id');
        })
        ->groupBy('users.email')
        ->selectRaw('users.email, count(professional_profiles.id) as profiles')
        ->pluck('profiles', 'users.email')
        ->map(fn (mixed $count): int => (int) $count)
        ->all();
}

it('semeia owner e profissionais com um perfil na própria clínica, e ninguém mais, mesmo semeando de novo', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-20 06:00:00', 'America/Sao_Paulo'));

    $this->seed(TestUsersSeeder::class);
    $this->seed(DemoAgendaSeeder::class);
    $this->seed(TestUsersSeeder::class);
    $this->seed(DemoAgendaSeeder::class);

    $counts = seededProfileCountByEmail();
    $attending = ['owner@luxclin.app.br', 'profissional@luxclin.app.br', 'leticia@luxclin.app.br', 'carolina@luxclin.app.br', 'henrique@luxclin.app.br'];

    expect(collect($counts)->only($attending)->all())->toEqual(array_fill_keys($attending, 1))
        ->and($counts['admin@luxclin.app.br'])->toBe(0)
        ->and(collect($counts)->except($attending)->filter()->all())->toBe([]);
});
