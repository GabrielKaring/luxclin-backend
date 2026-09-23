<?php

declare(strict_types=1);

use App\Models\Clinic;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

const PROFILE_URL = '/api/v1/clinic/settings';

function profileMember(Clinic $clinic, string $role): User
{
    app(PermissionRegistrar::class)->setPermissionsTeamId($clinic->id);

    $user = User::factory()->create(['clinic_id' => $clinic->id]);
    $user->assignRole($role);

    return $user;
}

beforeEach(function (): void {
    $this->clinic = Clinic::factory()->create([
        'name' => 'Clínica Aurora',
        'legal_name' => 'Aurora Estética e Bem-estar LTDA',
        'document' => '12.345.678/0001-90',
        'email' => 'contato@clinicaaurora.com.br',
        'phone' => '(47) 3333-4444',
        'city' => 'Itajaí',
        'state' => 'SC',
    ]);

    $this->admin = profileMember($this->clinic, 'admin');
});

describe('Configurações — dados cadastrais da clínica', function (): void {
    it('devolve os dados cadastrais com o endereço agrupado', function (): void {
        Passport::actingAs($this->admin);

        $this->getJson(PROFILE_URL)
            ->assertOk()
            ->assertJsonPath('data.name', 'Clínica Aurora')
            ->assertJsonPath('data.legal_name', 'Aurora Estética e Bem-estar LTDA')
            ->assertJsonPath('data.document', '12.345.678/0001-90')
            ->assertJsonPath('data.email', 'contato@clinicaaurora.com.br')
            ->assertJsonPath('data.phone', '(47) 3333-4444')
            ->assertJsonPath('data.address.city', 'Itajaí')
            ->assertJsonPath('data.address.state', 'SC');
    });

    it('salva os dados cadastrais e o endereço enviado agrupado', function (): void {
        Passport::actingAs($this->admin);

        $this->putJson(PROFILE_URL, [
            'name' => 'Clínica Aurora Centro',
            'legal_name' => 'Aurora Estética LTDA',
            'document' => '98.765.432/0001-10',
            'email' => 'oi@aurora.com.br',
            'phone' => '(47) 99999-0000',
            'address' => [
                'zip_code' => '88301-300',
                'street' => 'Rua das Camélias',
                'number' => '320',
                'district' => 'Centro',
                'city' => 'Itajaí',
                'state' => 'SC',
            ],
            'opening_time' => '08:00',
            'closing_time' => '18:00',
        ])
            ->assertOk()
            ->assertJsonPath('data.name', 'Clínica Aurora Centro')
            ->assertJsonPath('data.address.street', 'Rua das Camélias')
            ->assertJsonPath('data.address.number', '320');

        expect($this->clinic->fresh()->street)->toBe('Rua das Camélias')
            ->and($this->clinic->fresh()->zip_code)->toBe('88301-300');
    });

    it('recusa nome vazio e e-mail inválido', function (): void {
        Passport::actingAs($this->admin);

        $this->putJson(PROFILE_URL, [
            'name' => '',
            'email' => 'nao-e-email',
            'opening_time' => '08:00',
            'closing_time' => '18:00',
        ])->assertStatus(422);
    });

    it('não deixa a recepção alterar os dados da clínica', function (): void {
        Passport::actingAs(profileMember($this->clinic, 'receptionist'));

        $this->putJson(PROFILE_URL, [
            'name' => 'Outro nome',
            'opening_time' => '08:00',
            'closing_time' => '18:00',
        ])->assertForbidden();
    });
});
