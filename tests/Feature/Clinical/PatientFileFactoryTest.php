<?php

declare(strict_types=1);

use App\Models\ClientDocument;
use App\Models\Clinic;
use App\Models\ClinicalRecord;
use App\Models\ClinicalRecordPhoto;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Passport\Passport;

uses(RefreshDatabase::class);

describe('Factories de arquivo do paciente', function (): void {
    it('gera foto e miniatura na pasta da clínica do prontuário mesmo autenticado em outra clínica', function (): void {
        $clinicaDaFoto = Clinic::factory()->create();
        $record = ClinicalRecord::factory()->create(['clinic_id' => Clinic::factory()->create()->id]);
        Passport::actingAs(User::factory()->create(['clinic_id' => $clinicaDaFoto->id]));

        $photo = ClinicalRecordPhoto::factory()->create([
            'clinic_id' => $clinicaDaFoto->id,
            'clinical_record_id' => $record->id,
        ]);

        $pasta = "clinics/{$record->clinic_id}/clients/{$record->client_id}/photos/{$record->id}/";

        expect($photo->path)->toStartWith($pasta)->toEndWith('.jpg')
            ->and($photo->thumbnail_path)->toStartWith("{$pasta}thumb_");
    });

    it('gera documento na pasta da clínica e do paciente informados', function (): void {
        $clinic = Clinic::factory()->create();
        $client = User::factory()->create(['clinic_id' => $clinic->id]);

        $document = ClientDocument::factory()->create([
            'clinic_id' => $clinic->id,
            'client_id' => $client->id,
        ]);

        expect($document->path)->toStartWith("clinics/{$clinic->id}/clients/{$client->id}/documents/")
            ->toEndWith('.pdf');
    });

    it('gera documento sem atributos com paciente da mesma clínica e pasta coerente com os dois', function (): void {
        $document = ClientDocument::factory()->create();
        $client = User::query()->withoutGlobalScopes()->findOrFail($document->client_id);

        expect($client->clinic_id)->toBe($document->clinic_id)
            ->and($document->path)->toStartWith("clinics/{$document->clinic_id}/clients/{$document->client_id}/documents/")
            ->toEndWith('.pdf');
    });
});
