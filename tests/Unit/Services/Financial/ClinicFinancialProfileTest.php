<?php

declare(strict_types=1);

use App\Models\Clinic;
use App\Services\Financial\ClinicFinancialProfile;
use Illuminate\Foundation\Testing\RefreshDatabase;

/*
|--------------------------------------------------------------------------
| ClinicFinancialProfile — o que o financeiro precisa saber da clínica
|--------------------------------------------------------------------------
|
| Resolve o fuso em que a clínica vive o mês e se ela remunera por comissão.
| Clínica que não existe não pode derrubar um relatório de leitura: o fuso
| degrada para o da aplicação e a comissão, para desligada.
|
*/

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->profile = app(ClinicFinancialProfile::class);
});

it('devolve o fuso cadastrado na clínica', function (string $timezone): void {
    $clinic = Clinic::factory()->create(['timezone' => $timezone]);

    expect($this->profile->timezoneOf($clinic->id))->toBe($timezone);
})->with(['America/Sao_Paulo', 'America/Manaus', 'Europe/Lisbon', 'UTC']);

it('cai no fuso da aplicação quando a clínica não existe', function (): void {
    expect($this->profile->timezoneOf('01930000-0000-7000-8000-00000000dead'))
        ->toBe(config('app.timezone'));
});

it('trata como sem comissão a clínica que não existe', function (): void {
    expect($this->profile->usesCommission('01930000-0000-7000-8000-00000000dead'))->toBeFalse();
});

it('reflete a marca de comissão da clínica', function (bool $usesCommission): void {
    $clinic = Clinic::factory()->create(['uses_commission' => $usesCommission]);

    expect($this->profile->usesCommission($clinic->id))->toBe($usesCommission);
})->with([true, false]);

it('não confunde o perfil de duas clínicas com fusos diferentes', function (): void {
    $saoPaulo = Clinic::factory()->create(['timezone' => 'America/Sao_Paulo', 'uses_commission' => true]);
    $manaus = Clinic::factory()->create(['timezone' => 'America/Manaus', 'uses_commission' => false]);

    expect($this->profile->timezoneOf($saoPaulo->id))->toBe('America/Sao_Paulo')
        ->and($this->profile->timezoneOf($manaus->id))->toBe('America/Manaus')
        ->and($this->profile->usesCommission($saoPaulo->id))->toBeTrue()
        ->and($this->profile->usesCommission($manaus->id))->toBeFalse();
});

// ─── Competência montada no fuso da clínica ─────────────────────────────────

it('monta a competência do período informado no fuso da clínica', function (): void {
    $clinic = Clinic::factory()->create(['timezone' => 'America/Sao_Paulo']);

    $month = $this->profile->monthFor($clinic->id, '2026-05');

    expect($month->value)->toBe('2026-05')
        ->and($month->timezone)->toBe('America/Sao_Paulo')
        ->and($month->start->toDateTimeString())->toBe('2026-05-01 03:00:00')
        ->and($month->end()->toDateTimeString())->toBe('2026-06-01 03:00:00');
});

it('monta a competência no fuso da própria clínica, e não em um fuso fixo', function (): void {
    $clinic = Clinic::factory()->create(['timezone' => 'America/Manaus']);

    $month = $this->profile->monthFor($clinic->id, '2026-05');

    expect($month->timezone)->toBe('America/Manaus')
        ->and($month->start->toDateTimeString())->toBe('2026-05-01 04:00:00');
});

it('monta a competência no fuso da aplicação quando a clínica não existe', function (): void {
    $month = $this->profile->monthFor('01930000-0000-7000-8000-00000000dead', '2026-05');

    expect($month->timezone)->toBe(config('app.timezone'))
        ->and($month->start->toDateTimeString())->toBe('2026-05-01 00:00:00');
});
