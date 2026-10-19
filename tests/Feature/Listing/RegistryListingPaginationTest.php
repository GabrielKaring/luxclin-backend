<?php

declare(strict_types=1);

use App\Models\Clinic;
use App\Models\Procedure;
use App\Models\Room;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

function seedRegistryListing(string $url, string $clinicId, int $count, string $namePrefix, bool $active = true): void
{
    app(PermissionRegistrar::class)->setPermissionsTeamId($clinicId);

    foreach (range(1, $count) as $i) {
        $attributes = [
            'clinic_id' => $clinicId,
            'name' => sprintf('%s %02d', $namePrefix, $i),
            'is_active' => $active,
        ];

        match ($url) {
            '/api/v1/clients' => User::factory()->create($attributes)->assignRole('client'),
            '/api/v1/procedures' => Procedure::factory()->create($attributes),
            '/api/v1/rooms' => Room::factory()->create($attributes),
        };
    }
}

beforeEach(function (): void {
    $this->clinic = Clinic::factory()->create();

    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);

    $this->admin = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
    $this->admin->assignRole('admin');
});

dataset('listagens de cadastro', [
    'pacientes' => '/api/v1/clients',
    'procedimentos' => '/api/v1/procedures',
    'salas' => '/api/v1/rooms',
]);

it('aplica cada tamanho de página aceito e devolve o valor em meta.per_page', function (string $url): void {
    seedRegistryListing($url, $this->clinic->id, 26, 'Item');

    Passport::actingAs($this->admin);

    foreach ([10 => 3, 25 => 2, 50 => 1, 100 => 1] as $perPage => $lastPage) {
        $response = $this->getJson("{$url}?per_page={$perPage}")
            ->assertOk()
            ->assertJsonPath('meta.per_page', $perPage)
            ->assertJsonPath('meta.last_page', $lastPage)
            ->assertJsonPath('meta.total', 26);

        expect($response->json('data'))->toHaveCount(min($perPage, 26));
    }
})->with('listagens de cadastro');

it('devolve 15 por página quando per_page não vem', function (string $url): void {
    seedRegistryListing($url, $this->clinic->id, 16, 'Item');

    Passport::actingAs($this->admin);

    $response = $this->getJson($url)
        ->assertOk()
        ->assertJsonPath('meta.per_page', 15)
        ->assertJsonPath('meta.last_page', 2);

    expect($response->json('data'))->toHaveCount(15);
})->with('listagens de cadastro');

it('navega pelas páginas e, além da última, devolve data vazio com o meta da listagem', function (string $url): void {
    seedRegistryListing($url, $this->clinic->id, 12, 'Item');

    Passport::actingAs($this->admin);

    $firstPage = $this->getJson("{$url}?per_page=10&page=1")->assertOk();
    $secondPage = $this->getJson("{$url}?per_page=10&page=2")
        ->assertOk()
        ->assertJsonPath('meta.current_page', 2);

    expect(collect($secondPage->json('data'))->pluck('id')->all())
        ->toHaveCount(2)
        ->not->toContain(...collect($firstPage->json('data'))->pluck('id')->all());

    $this->getJson("{$url}?per_page=10&page=5")
        ->assertOk()
        ->assertJsonPath('data', [])
        ->assertJsonPath('meta.current_page', 5)
        ->assertJsonPath('meta.last_page', 2)
        ->assertJsonPath('meta.per_page', 10)
        ->assertJsonPath('meta.total', 12);
})->with('listagens de cadastro');

it('pagina só o que casa com search e active, sem contar a outra clínica no total', function (string $url): void {
    seedRegistryListing($url, $this->clinic->id, 12, 'Alvo');
    seedRegistryListing($url, $this->clinic->id, 3, 'Outro');
    seedRegistryListing($url, $this->clinic->id, 3, 'Alvo Inativo', active: false);
    seedRegistryListing($url, Clinic::factory()->create()->id, 5, 'Alvo');

    Passport::actingAs($this->admin);

    $response = $this->getJson("{$url}?search=alvo&active=true&per_page=10&page=2")
        ->assertOk()
        ->assertJsonPath('meta.total', 12)
        ->assertJsonPath('meta.last_page', 2);

    $names = collect($response->json('data'))->map(fn (array $item): string => $item['full_name'] ?? $item['name']);

    expect($names->all())->toBe(['Alvo 11', 'Alvo 12']);
})->with('listagens de cadastro');

it('recusa per_page fora de 10, 25, 50 e 100 com VALIDATION_ERROR', function (string $url, string $perPage): void {
    Passport::actingAs($this->admin);

    $this->getJson("{$url}?per_page={$perPage}")
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonStructure(['details' => ['per_page']]);
})->with('listagens de cadastro')->with(['0', '7', '10.5', 'abc', '101']);

it('recusa search acima de 255 caracteres com VALIDATION_ERROR', function (string $url): void {
    Passport::actingAs($this->admin);

    $this->getJson("{$url}?search=".str_repeat('a', 256))
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonStructure(['details' => ['search']]);
})->with('listagens de cadastro');

it('recusa active fora de true, false, 1 e 0 com VALIDATION_ERROR', function (string $url): void {
    Passport::actingAs($this->admin);

    $this->getJson("{$url}?active=talvez")
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonStructure(['details' => ['active']]);
})->with('listagens de cadastro');
