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
            'document' => '11.222.333/0001-81',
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

        expect($this->clinic->fresh()->document)->toBe('11222333000181')
            ->and($this->clinic->fresh()->street)->toBe('Rua das Camélias')
            ->and($this->clinic->fresh()->zip_code)->toBe('88301-300');
    });

    it('recusa no campo do CNPJ o inválido e o de outra clínica, sem revelar a dona nem mexer no gravado', function (string $cnpj, string $mensagem): void {
        Clinic::factory()->create(['name' => 'Clínica Vizinha Sigilosa', 'document' => '11444777000161']);
        Clinic::factory()->create(['name' => 'Clínica Encerrada Sigilosa', 'document' => '45997418000153'])->delete();
        Passport::actingAs($this->admin);

        $resposta = $this->putJson(PROFILE_URL, [
            'document' => $cnpj,
            'opening_time' => '08:00',
            'closing_time' => '18:00',
        ])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'VALIDATION_ERROR')
            ->assertJsonPath('details.document', [$mensagem]);

        expect($resposta->getContent())->not->toContain('Sigilosa')
            ->and($this->clinic->fresh()->document)->toBe('12.345.678/0001-90');
    })->with([
        'dígito verificador errado' => ['98.765.432/0001-10', 'Informe um CNPJ válido.'],
        'de outra clínica, com máscara' => ['11.444.777/0001-61', 'Este CNPJ já está cadastrado em outra clínica.'],
        'de outra clínica, sem máscara' => ['11444777000161', 'Este CNPJ já está cadastrado em outra clínica.'],
        'de clínica removida' => ['45.997.418/0001-53', 'Este CNPJ já está cadastrado em outra clínica.'],
    ]);

    it('recusa remover o CNPJ já cadastrado e o mantém', function (?string $vazio): void {
        Passport::actingAs($this->admin);

        $this->putJson(PROFILE_URL, [
            'document' => $vazio,
            'opening_time' => '08:00',
            'closing_time' => '18:00',
        ])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'VALIDATION_ERROR')
            ->assertJsonPath('details.document', ['O CNPJ da clínica não pode ser removido.']);

        expect($this->clinic->fresh()->document)->toBe('12.345.678/0001-90');
    })->with([
        'nulo' => [null],
        'texto vazio' => [''],
    ]);

    it('aceita CNPJ nulo da clínica que ainda não tem CNPJ', function (): void {
        $this->clinic->update(['document' => null]);
        Passport::actingAs($this->admin);

        $this->putJson(PROFILE_URL, [
            'document' => null,
            'opening_time' => '08:00',
            'closing_time' => '18:00',
        ])->assertOk();

        expect($this->clinic->fresh()->document)->toBeNull();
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
});
