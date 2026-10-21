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

        expect($photo->clinic_id)->toBe($clinicaDaFoto->id)
            ->and($photo->path)->toStartWith($pasta)->toEndWith('.jpg')
            ->and($photo->thumbnail_path)->toStartWith("{$pasta}thumb_");
    });

    it('gera fotos sem atributos cada uma na clínica do próprio prontuário', function (): void {
        $photos = ClinicalRecordPhoto::factory()->count(3)->create();
        $records = ClinicalRecord::query()->withoutGlobalScopes()->whereIn('id', $photos->pluck('clinical_record_id'))->pluck('clinic_id', 'id');

        expect($records->unique())->toHaveCount(3)
            ->and($photos->map(fn (ClinicalRecordPhoto $photo) => $photo->clinic_id)->all())
            ->toBe($photos->map(fn (ClinicalRecordPhoto $photo) => $records[$photo->clinical_record_id])->all());
    });

    it('gera foto na clínica do prontuário informado', function (Closure $make): void {
        $record = ClinicalRecord::factory()->create();

        expect($make($record)->clinic_id)->toBe($record->clinic_id);
    })->with([
        'pelo id' => fn (ClinicalRecord $record) => ClinicalRecordPhoto::factory()->create(['clinical_record_id' => $record->id]),
        'pela relação' => fn (ClinicalRecord $record) => ClinicalRecordPhoto::factory()->for($record, 'clinicalRecord')->create(),
    ]);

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
