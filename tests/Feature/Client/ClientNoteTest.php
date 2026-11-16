<?php

declare(strict_types=1);

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\ClientNote;
use App\Models\Clinic;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

function noteMember(Clinic $clinic, string $role): User
{
    app(PermissionRegistrar::class)->setPermissionsTeamId($clinic->id);

    $user = User::factory()->create(['clinic_id' => $clinic->id]);
    $user->assignRole($role);

    return $user;
}

function noteUrl(User $client, ?string $id = null): string
{
    return '/api/v1/clients/'.$client->id.'/notes'.($id === null ? '' : '/'.$id);
}

function noteBy(Clinic $clinic, User $client, User $author, string $content, ?string $createdAt = null): ClientNote
{
    return ClientNote::factory()->create(array_filter([
        'clinic_id' => $clinic->id,
        'client_id' => $client->id,
        'author_id' => $author->id,
        'content' => $content,
        'created_at' => $createdAt,
    ]));
}

function noteAttendance(Clinic $clinic, User $professional, User $client): void
{
    Appointment::factory()->create([
        'clinic_id' => $clinic->id,
        'client_id' => $client->id,
        'professional_id' => $professional->id,
        'status' => AppointmentStatus::Completed,
    ]);
}

beforeEach(function (): void {
    $this->clinic = Clinic::factory()->create();
    $this->admin = noteMember($this->clinic, 'admin');
    $this->professional = noteMember($this->clinic, 'professional');
    $this->client = noteMember($this->clinic, 'client');

    noteAttendance($this->clinic, $this->professional, $this->client);
});

describe('Anotações clínicas', function (): void {
    it('registra a anotação assinada por quem escreveu', function (): void {
        Passport::actingAs($this->professional);

        $this->postJson(noteUrl($this->client), ['content' => 'Relatou melhora após a segunda sessão.'])
            ->assertCreated()
            ->assertJsonPath('data.content', 'Relatou melhora após a segunda sessão.')
            ->assertJsonPath('data.author.id', $this->professional->id)
            ->assertJsonPath('data.author.name', $this->professional->name)
            ->assertJsonPath('data.can_edit', true);

        $this->assertDatabaseHas('client_notes', [
            'client_id' => $this->client->id,
            'author_id' => $this->professional->id,
        ]);
    });

    it('lista da mais recente para a mais antiga e diz quais o usuário pode alterar', function (): void {
        $colega = noteMember($this->clinic, 'professional');
        noteAttendance($this->clinic, $colega, $this->client);

        noteBy($this->clinic, $this->client, $this->professional, 'Primeira', '2026-09-01 10:00:00');
        noteBy($this->clinic, $this->client, $colega, 'Segunda', '2026-09-10 10:00:00');

        Passport::actingAs($this->professional);

        $this->getJson(noteUrl($this->client))
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.content', 'Segunda')
            ->assertJsonPath('data.0.can_edit', false)
            ->assertJsonPath('data.1.content', 'Primeira')
            ->assertJsonPath('data.1.can_edit', true);
    });

    it('deixa o autor corrigir e excluir a própria anotação', function (): void {
        $nota = noteBy($this->clinic, $this->client, $this->professional, 'Texto antigo');

        Passport::actingAs($this->professional);

        $this->putJson(noteUrl($this->client, $nota->id), ['content' => 'Texto corrigido'])
            ->assertOk()
            ->assertJsonPath('data.content', 'Texto corrigido')
            ->assertJsonPath('data.can_edit', true);

        $this->deleteJson(noteUrl($this->client, $nota->id))->assertNoContent();

        $this->assertSoftDeleted('client_notes', ['id' => $nota->id]);
    });

    it('recusa com 403 a correção e a exclusão de anotação de outro profissional', function (): void {
        $colega = noteMember($this->clinic, 'professional');
        noteAttendance($this->clinic, $colega, $this->client);
        $nota = noteBy($this->clinic, $this->client, $this->professional, 'Original');

        Passport::actingAs($colega);

        $this->putJson(noteUrl($this->client, $nota->id), ['content' => 'Alterado'])
            ->assertForbidden()
            ->assertJsonPath('code', 'FORBIDDEN');

        $this->deleteJson(noteUrl($this->client, $nota->id))
            ->assertForbidden()
            ->assertJsonPath('code', 'FORBIDDEN');

        expect($nota->fresh()->content)->toBe('Original');
    });

    it('deixa admin e owner alterarem anotação de outro autor', function (string $role): void {
        $gestor = noteMember($this->clinic, $role);
        $nota = noteBy($this->clinic, $this->client, $this->professional, 'Original');

        Passport::actingAs($gestor);

        $this->putJson(noteUrl($this->client, $nota->id), ['content' => 'Revisado'])
            ->assertOk()
            ->assertJsonPath('data.content', 'Revisado')
            ->assertJsonPath('data.author.id', $this->professional->id);

        $this->deleteJson(noteUrl($this->client, $nota->id))->assertNoContent();
    })->with(['admin']);

    it('recusa anotação vazia ou acima de 5000 caracteres', function (?string $content): void {
        Passport::actingAs($this->professional);

        $this->postJson(noteUrl($this->client), ['content' => $content])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'VALIDATION_ERROR')
            ->assertJsonValidationErrors('content', 'details');
    })->with([
        'vazia' => [''],
        'longa demais' => [str_repeat('a', 5001)],
    ]);

    it('não alcança anotação de outro paciente pela rota', function (): void {
        $outroPaciente = noteMember($this->clinic, 'client');
        $nota = noteBy($this->clinic, $outroPaciente, $this->admin, 'Alheia');

        Passport::actingAs($this->admin);

        $this->putJson(noteUrl($this->client, $nota->id), ['content' => 'Invadido'])->assertNotFound();
        $this->deleteJson(noteUrl($this->client, $nota->id))->assertNotFound();

        expect($nota->fresh()->content)->toBe('Alheia');
    });

    it('não alcança paciente nem anotação de outra clínica', function (): void {
        $outraClinica = Clinic::factory()->create();
        $pacienteAlheio = noteMember($outraClinica, 'client');
        $autorAlheio = noteMember($outraClinica, 'admin');
        $nota = noteBy($outraClinica, $pacienteAlheio, $autorAlheio, 'De outra clínica');

        Passport::actingAs($this->admin);

        $this->getJson(noteUrl($pacienteAlheio))->assertNotFound();
        $this->deleteJson(noteUrl($pacienteAlheio, $nota->id))->assertNotFound();
        $this->deleteJson(noteUrl($this->client, $nota->id))->assertNotFound();
    });

    it('não entrega anotações de paciente que o profissional não atendeu', function (): void {
        $estranho = noteMember($this->clinic, 'professional');
        noteBy($this->clinic, $this->client, $this->professional, 'Sigilosa');

        Passport::actingAs($estranho);

        $this->getJson(noteUrl($this->client))->assertNotFound();
        $this->postJson(noteUrl($this->client), ['content' => 'Tentativa'])->assertNotFound();
    });
});

describe('Anotações clínicas — quem vê o cadastro e escreve prontuário, sem medical-records.full-access', function (): void {
    it('responde 404 ao registrar, corrigir e excluir anotação de paciente que não atendeu, sem gravar nada, mesmo sendo o autor', function (): void {
        $leitor = noteMember($this->clinic, 'receptionist');
        $leitor->givePermissionTo(['medical-records.view', 'medical-records.create', 'medical-records.update']);
        $propria = noteBy($this->clinic, $this->client, $leitor, 'Original');

        Passport::actingAs($leitor->fresh());

        $this->postJson(noteUrl($this->client), ['content' => 'Nova'])
            ->assertNotFound()
            ->assertJsonPath('code', 'NOT_FOUND');
        $this->putJson(noteUrl($this->client, $propria->id), ['content' => 'Alterada'])
            ->assertNotFound()
            ->assertJsonPath('code', 'NOT_FOUND');
        $this->deleteJson(noteUrl($this->client, $propria->id))
            ->assertNotFound()
            ->assertJsonPath('code', 'NOT_FOUND');

        expect(ClientNote::query()->where('client_id', $this->client->id)->pluck('content')->all())->toBe(['Original']);
    });
});
