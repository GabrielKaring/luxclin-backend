<?php

declare(strict_types=1);

use App\Enums\AppointmentStatus;
use App\Enums\ClientDocumentCategory;
use App\Models\Appointment;
use App\Models\ClientDocument;
use App\Models\Clinic;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

function documentMember(Clinic $clinic, string $role): User
{
    app(PermissionRegistrar::class)->setPermissionsTeamId($clinic->id);

    $user = User::factory()->create(['clinic_id' => $clinic->id]);
    $user->assignRole($role);

    return $user;
}

function documentUrl(User $client, ?string $id = null): string
{
    return '/api/v1/clients/'.$client->id.'/documents'.($id === null ? '' : '/'.$id);
}

function documentKeyPattern(Clinic $clinic, User $client, string $extension): string
{
    $pasta = preg_quote("clinics/{$clinic->id}/clients/{$client->id}/documents/", '#');

    return "#^{$pasta}[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\.{$extension}$#";
}

function storedDocumentFor(Clinic $clinic, User $client, array $attributes = []): ClientDocument
{
    $document = ClientDocument::factory()->create([
        'clinic_id' => $clinic->id,
        'client_id' => $client->id,
        'path' => 'client-documents/'.$client->id.'/'.fake()->uuid().'.pdf',
        ...$attributes,
    ]);

    Storage::disk($document->disk)->put($document->path, '%PDF-1.4 conteudo');

    return $document;
}

beforeEach(function (): void {
    config(['clinical.disk' => 'clinical']);
    Storage::fake('clinical');

    $this->clinic = Clinic::factory()->create();
    $this->admin = documentMember($this->clinic, 'admin');
    $this->professional = documentMember($this->clinic, 'professional');
    $this->client = documentMember($this->clinic, 'client');

    Appointment::factory()->create([
        'clinic_id' => $this->clinic->id,
        'client_id' => $this->client->id,
        'professional_id' => $this->professional->id,
        'status' => AppointmentStatus::Completed,
    ]);
});

describe('Documentos do paciente', function (): void {
    it('anexa o PDF no disco clínico com o nome informado', function (): void {
        Passport::actingAs($this->professional);

        $response = $this->postJson(documentUrl($this->client), [
            'file' => UploadedFile::fake()->create('termo.pdf', 120, 'application/pdf'),
            'category' => 'consent',
            'name' => 'Termo assinado',
        ])
            ->assertCreated()
            ->assertJsonPath('data.name', 'Termo assinado')
            ->assertJsonPath('data.category', 'consent')
            ->assertJsonPath('data.category_label', 'Termo de consentimento')
            ->assertJsonPath('data.mime_type', 'application/pdf')
            ->assertJsonPath('data.size', 120 * 1024)
            ->assertJsonPath('data.uploaded_by.id', $this->professional->id)
            ->assertJsonPath('data.can_delete', true);

        $document = ClientDocument::query()->findOrFail($response->json('data.id'));

        expect($document->path)->toMatch(documentKeyPattern($this->clinic, $this->client, 'pdf'))
            ->and($response->json('data.url'))->toBeString()->not->toBeEmpty();

        Storage::disk('clinical')->assertExists($document->path);
    });

    it('grava o documento na pasta da clínica de quem envia e do paciente da rota, sem usar nome nem ids da requisição', function (): void {
        $outraClinica = Clinic::factory()->create();
        $pacienteAlheio = User::factory()->create(['clinic_id' => $outraClinica->id]);

        Passport::actingAs($this->professional);

        $response = $this->postJson(documentUrl($this->client), [
            'file' => UploadedFile::fake()->create('../../malicioso.png', 50, 'application/pdf'),
            'category' => 'exam',
            'clinic_id' => $outraClinica->id,
            'client_id' => $pacienteAlheio->id,
        ])->assertCreated();

        $document = ClientDocument::query()->findOrFail($response->json('data.id'));

        expect($document->path)->toMatch(documentKeyPattern($this->clinic, $this->client, 'pdf'));

        Storage::disk('clinical')->assertExists($document->path);
    });

    it('usa o nome original do arquivo quando o nome não vem', function (): void {
        Passport::actingAs($this->admin);

        $this->postJson(documentUrl($this->client), [
            'file' => UploadedFile::fake()->image('hemograma.png'),
            'category' => 'exam',
        ])
            ->assertCreated()
            ->assertJsonPath('data.name', 'hemograma.png')
            ->assertJsonPath('data.mime_type', 'image/png')
            ->assertJsonPath('data.category_label', 'Exame');
    });

    it('lista do mais recente para o mais antigo', function (): void {
        storedDocumentFor($this->clinic, $this->client, ['name' => 'Antigo', 'created_at' => '2026-09-01 10:00:00']);
        storedDocumentFor($this->clinic, $this->client, [
            'name' => 'Recente',
            'category' => ClientDocumentCategory::Prescription,
            'created_at' => '2026-09-10 10:00:00',
        ]);

        Passport::actingAs($this->professional);

        $this->getJson(documentUrl($this->client))
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.name', 'Recente')
            ->assertJsonPath('data.0.category_label', 'Receita')
            ->assertJsonPath('data.1.name', 'Antigo');
    });

    it('serve o binário pela URL assinada com o tipo salvo e exibição inline', function (): void {
        $disk = 'documents_served';
        Storage::fake($disk);
        config([
            "filesystems.disks.{$disk}" => ['driver' => 'local', 'root' => Storage::disk($disk)->path(''), 'throw' => true],
        ]);
        Storage::forgetDisk($disk);

        storedDocumentFor($this->clinic, $this->client, ['disk' => $disk, 'name' => 'Termo "assinado"/v2']);

        Passport::actingAs($this->admin);

        $url = $this->getJson(documentUrl($this->client))->json('data.0.url');

        expect($url)->toContain('/api/v1/clinical/documents/');

        $this->app['auth']->forgetGuards();

        $response = $this->get($url)->assertOk();

        expect($response->headers->get('Content-Type'))->toBe('application/pdf')
            ->and($response->headers->get('Content-Disposition'))->toStartWith('inline;')
            ->and($response->headers->get('Content-Disposition'))->not->toContain('/')
            ->and($response->headers->get('Content-Disposition'))->toContain('.pdf');
    });

    it('recusa a URL de documento sem assinatura válida', function (): void {
        $document = storedDocumentFor($this->clinic, $this->client);

        $this->get('/api/v1/clinical/documents/'.$document->id)->assertForbidden();
    });

    it('diz na listagem quais documentos o usuário pode remover', function (): void {
        $colega = documentMember($this->clinic, 'professional');
        storedDocumentFor($this->clinic, $this->client, [
            'name' => 'Do colega',
            'uploaded_by' => $colega->id,
            'created_at' => '2026-09-10 10:00:00',
        ]);
        storedDocumentFor($this->clinic, $this->client, [
            'name' => 'Próprio',
            'uploaded_by' => $this->professional->id,
            'created_at' => '2026-09-01 10:00:00',
        ]);

        Passport::actingAs($this->professional);

        $this->getJson(documentUrl($this->client))
            ->assertOk()
            ->assertJsonPath('data.0.name', 'Do colega')
            ->assertJsonPath('data.0.can_delete', false)
            ->assertJsonPath('data.1.name', 'Próprio')
            ->assertJsonPath('data.1.can_delete', true);

        Passport::actingAs($this->admin);

        $this->getJson(documentUrl($this->client))
            ->assertOk()
            ->assertJsonPath('data.0.can_delete', true)
            ->assertJsonPath('data.1.can_delete', true);
    });

    it('remove a linha e o binário do documento de quem enviou', function (): void {
        $document = storedDocumentFor($this->clinic, $this->client, ['uploaded_by' => $this->professional->id]);

        Passport::actingAs($this->professional);

        $this->deleteJson(documentUrl($this->client, $document->id))->assertNoContent();

        $this->assertDatabaseMissing('client_documents', ['id' => $document->id]);
        Storage::disk('clinical')->assertMissing($document->path);
    });

    it('recusa com 403 a exclusão de documento enviado por outro profissional', function (): void {
        $colega = documentMember($this->clinic, 'professional');
        $document = storedDocumentFor($this->clinic, $this->client, ['uploaded_by' => $colega->id]);

        Passport::actingAs($this->professional);

        $this->deleteJson(documentUrl($this->client, $document->id))
            ->assertForbidden()
            ->assertJsonPath('code', 'FORBIDDEN');

        $this->assertDatabaseHas('client_documents', ['id' => $document->id]);
        Storage::disk('clinical')->assertExists($document->path);
    });

    it('deixa admin e owner removerem documento de outro autor', function (string $role): void {
        $gestor = documentMember($this->clinic, $role);
        $document = storedDocumentFor($this->clinic, $this->client, ['uploaded_by' => $this->professional->id]);

        Passport::actingAs($gestor);

        $this->deleteJson(documentUrl($this->client, $document->id))->assertNoContent();

        $this->assertDatabaseMissing('client_documents', ['id' => $document->id]);
        Storage::disk('clinical')->assertMissing($document->path);
    })->with(['admin']);

    it('recusa categoria fora do domínio', function (): void {
        Passport::actingAs($this->admin);

        $this->postJson(documentUrl($this->client), [
            'file' => UploadedFile::fake()->create('termo.pdf', 10, 'application/pdf'),
            'category' => 'contrato',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('category', 'details');
    });

    it('recusa tipo de arquivo fora de PDF, JPEG e PNG', function (): void {
        Passport::actingAs($this->admin);

        $this->postJson(documentUrl($this->client), [
            'file' => UploadedFile::fake()->create('planilha.pdf', 10, 'text/html'),
            'category' => 'other',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('file', 'details');

        expect(Storage::disk('clinical')->allFiles())->toBe([]);
    });

    it('recusa arquivo acima de 8 MB', function (): void {
        Passport::actingAs($this->admin);

        $this->postJson(documentUrl($this->client), [
            'file' => UploadedFile::fake()->create('exame.pdf', 7813, 'application/pdf'),
            'category' => 'exam',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('file', 'details');
    });

    it('não alcança documento de outro paciente pela rota', function (): void {
        $outroPaciente = documentMember($this->clinic, 'client');
        $document = storedDocumentFor($this->clinic, $outroPaciente);

        Passport::actingAs($this->admin);

        $this->deleteJson(documentUrl($this->client, $document->id))->assertNotFound();

        Storage::disk('clinical')->assertExists($document->path);
    });

    it('não alcança paciente nem documento de outra clínica', function (): void {
        $outraClinica = Clinic::factory()->create();
        $pacienteAlheio = documentMember($outraClinica, 'client');
        $document = storedDocumentFor($outraClinica, $pacienteAlheio);

        Passport::actingAs($this->admin);

        $this->getJson(documentUrl($pacienteAlheio))->assertNotFound();
        $this->deleteJson(documentUrl($this->client, $document->id))->assertNotFound();

        Storage::disk('clinical')->assertExists($document->path);
    });

    it('não entrega documentos de paciente que o profissional não atendeu', function (): void {
        $estranho = documentMember($this->clinic, 'professional');
        storedDocumentFor($this->clinic, $this->client);

        Passport::actingAs($estranho);

        $this->getJson(documentUrl($this->client))->assertNotFound();
    });
});

describe('Documentos do paciente — quem vê o cadastro e escreve prontuário, sem medical-records.full-access', function (): void {
    it('responde 404 ao anexar e ao remover documento de paciente que não atendeu, sem gravar nem apagar, mesmo tendo enviado', function (): void {
        $leitor = documentMember($this->clinic, 'receptionist');
        $leitor->givePermissionTo(['medical-records.view', 'medical-records.create', 'medical-records.update']);
        $proprio = storedDocumentFor($this->clinic, $this->client, ['uploaded_by' => $leitor->id]);

        Passport::actingAs($leitor->fresh());

        $this->postJson(documentUrl($this->client), [
            'file' => UploadedFile::fake()->create('termo.pdf', 120, 'application/pdf'),
            'category' => 'consent',
        ])
            ->assertNotFound()
            ->assertJsonPath('code', 'NOT_FOUND');
        $this->deleteJson(documentUrl($this->client, $proprio->id))
            ->assertNotFound()
            ->assertJsonPath('code', 'NOT_FOUND');

        expect(ClientDocument::query()->where('client_id', $this->client->id)->pluck('id')->all())->toBe([$proprio->id])
            ->and(Storage::disk('clinical')->allFiles())->toBe([$proprio->path]);
    });
});
