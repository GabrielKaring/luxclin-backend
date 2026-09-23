<?php

declare(strict_types=1);

use App\Models\Clinic;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

const SESSIONS_URL = '/api/v1/auth/sessions';

beforeEach(function (): void {
    $this->clinic = Clinic::factory()->create();

    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);

    $this->user = User::factory()->create(['clinic_id' => $this->clinic->id]);
    $this->user->assignRole('admin');
});

describe('Segurança — sessões da conta', function (): void {
    it('responde a listagem da própria conta', function (): void {
        Passport::actingAs($this->user);

        $this->getJson(SESSIONS_URL)
            ->assertOk()
            ->assertJsonStructure(['data']);
    });

    it('não lista sessão de outra conta', function (): void {
        $outro = User::factory()->create(['clinic_id' => $this->clinic->id]);
        Passport::actingAs($outro);
        $this->getJson(SESSIONS_URL)->assertOk();

        Passport::actingAs($this->user);

        $resposta = $this->getJson(SESSIONS_URL)->assertOk();

        expect(collect($resposta->json('data'))->pluck('id'))->not->toContain($outro->id);
    });

    it('recusa encerrar sessão que não é da conta', function (): void {
        Passport::actingAs($this->user);

        $this->deleteJson(SESSIONS_URL.'/01900000-0000-7000-8000-000000000001')->assertNotFound();
    });

    it('exige autenticação', function (): void {
        $this->getJson(SESSIONS_URL)->assertUnauthorized();
    });
});
