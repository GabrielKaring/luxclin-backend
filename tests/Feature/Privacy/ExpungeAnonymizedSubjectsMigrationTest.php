<?php

declare(strict_types=1);

use App\Models\ClientAlert;
use App\Models\ClientDocument;
use App\Models\ClientNote;
use App\Models\Clinic;
use App\Models\ClinicalRecord;
use App\Models\ClinicalRecordPhoto;
use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

function expungeAnonymizedSubjectsMigration(): Migration
{
    return require database_path('migrations/2026_09_28_000001_expunge_pii_from_activity_log_of_anonymized_subjects.php');
}

function legacySubject(Clinic $clinic, int $n = 1): array
{
    app(PermissionRegistrar::class)->setPermissionsTeamId($clinic->id);

    $pii = ['name' => "Heloísa Barcellos Prado {$n}", 'email' => "heloisa.prado{$n}@exemplo.com", 'cpf' => sprintf('321.654.987-%02d', $n)];
    $previous = ['name' => "Heloísa Prado Antiga {$n}", 'email' => "heloisa.antiga{$n}@exemplo.com", 'cpf' => sprintf('789.456.123-%02d', $n)];
    $documentNames = ["Laudo Heloísa Prado {$n}.pdf", "Exame reservado Prado {$n}.pdf"];
    $photoName = "heloisa-prado-perfil-{$n}.jpg";

    $client = User::factory()->create(['clinic_id' => $clinic->id, 'is_active' => true, ...$pii]);
    $client->assignRole('client');
    $client->update($previous);

    $document = ClientDocument::factory()->create([
        'clinic_id' => $clinic->id,
        'client_id' => $client->id,
        'name' => $documentNames[0],
    ]);
    $document->update(['name' => $documentNames[1]]);
    $document->delete();

    $record = ClinicalRecord::factory()->create([
        'clinic_id' => $clinic->id,
        'client_id' => $client->id,
        'professional_id' => User::factory()->create(['clinic_id' => $clinic->id])->id,
    ]);
    $photo = ClinicalRecordPhoto::factory()->create([
        'clinic_id' => $clinic->id,
        'clinical_record_id' => $record->id,
        'disk' => config('clinical.disk'),
        'original_name' => $photoName,
    ]);
    $photo->delete();

    $noteTexts = ["Heloísa Prado relatou enxaqueca {$n}", "Heloísa Prado corrigiu: sem enxaqueca {$n}"];
    $note = ClientNote::factory()->create([
        'clinic_id' => $clinic->id,
        'client_id' => $client->id,
        'author_id' => $record->professional_id,
        'content' => $noteTexts[0],
    ]);
    $note->update(['content' => $noteTexts[1]]);

    $alertTexts = ["Heloísa Prado alérgica a látex {$n}", "Heloísa Prado alérgica a iodo {$n}"];
    $alert = ClientAlert::factory()->create([
        'clinic_id' => $clinic->id,
        'client_id' => $client->id,
        'description' => $alertTexts[0],
    ]);
    $alert->update(['description' => $alertTexts[1]]);

    return [
        'client' => $client,
        'document' => $document,
        'photo' => $photo,
        'note' => $note,
        'alert' => $alert,
        'pii' => [...array_values($pii), ...array_values($previous), ...$documentNames, $photoName, ...$noteTexts, ...$alertTexts],
    ];
}

function legacyAnonymize(User $client): void
{
    $client->update([
        'name' => 'Titular anonimizado',
        'email' => "anon-{$client->id}@anonimizado.invalid",
        'cpf' => null,
        'is_active' => false,
        'anonymized_at' => now(),
    ]);
}

function legacyRows(array $subject): array
{
    return DB::table('activity_log')
        ->whereIn('subject_id', [$subject['client']->id, $subject['document']->id, $subject['photo']->id, $subject['note']->id, $subject['alert']->id])
        ->orderBy('id')
        ->get()
        ->map(fn ($row): array => (array) $row)
        ->all();
}

function legacyShape(array $rows): array
{
    return array_map(fn (array $row): array => [$row['id'], $row['subject_type'], $row['event'], $row['description']], $rows);
}

function legacySerializedProperties(array $rows): string
{
    return implode("\n", array_map(fn (string $properties): string => json_encode(json_decode($properties, true), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), array_column($rows, 'properties')));
}

beforeEach(function (): void {
    Storage::fake(config('clinical.disk'));

    $this->clinic = Clinic::factory()->create();
});

describe('migration de expurgo dos titulares já anonimizados', function (): void {
    it('remove a PII do histórico do titular, dos documentos e das fotos, mantendo linhas, eventos e chaves sem PII', function (): void {
        $subject = legacySubject($this->clinic);
        legacyAnonymize($subject['client']);
        $before = legacyRows($subject);

        expect(legacySerializedProperties($before))->toContain(...$subject['pii'])
            ->and(auth('api')->check())->toBeFalse();

        expungeAnonymizedSubjectsMigration()->up();

        $after = legacyRows($subject);
        $serialized = legacySerializedProperties($after);

        expect(legacyShape($after))->toBe(legacyShape($before));

        foreach ($subject['pii'] as $value) {
            expect($serialized)->not->toContain($value);
        }

        $byEvent = fn (string $type, string $event): array => json_decode(collect($after)->where('subject_type', $type)->firstWhere('event', $event)['properties'], true);

        expect($byEvent($subject['client']->getMorphClass(), 'created')['attributes'])->toMatchArray(['clinic_id' => $this->clinic->id, 'is_active' => true])
            ->and($byEvent($subject['document']->getMorphClass(), 'deleted')['old'])->toHaveKey('category')
            ->and($byEvent($subject['document']->getMorphClass(), 'deleted')['old']['client_id'])->toBe($subject['client']->id)
            ->and($byEvent($subject['photo']->getMorphClass(), 'deleted')['old'])->toHaveKey('type')
            ->and($byEvent($subject['photo']->getMorphClass(), 'deleted')['old']['clinical_record_id'])->toBe($subject['photo']->clinical_record_id);
    });

    it('trata todos os titulares anonimizados, inclusive os de outra clínica e os excluídos com soft delete', function (): void {
        $sameClinic = legacySubject($this->clinic, 1);
        $otherClinic = legacySubject(Clinic::factory()->create(), 2);
        $softDeleted = legacySubject(Clinic::factory()->create(), 3);

        foreach ([$sameClinic, $otherClinic, $softDeleted] as $subject) {
            legacyAnonymize($subject['client']);
        }
        $softDeleted['client']->delete();

        expungeAnonymizedSubjectsMigration()->up();

        foreach ([$sameClinic, $otherClinic, $softDeleted] as $subject) {
            $serialized = legacySerializedProperties(legacyRows($subject));

            foreach ($subject['pii'] as $value) {
                expect($serialized)->not->toContain($value);
            }
        }
    });

    it('não altera nenhum log de titular não anonimizado, da mesma clínica ou de outra', function (): void {
        $anonymized = legacySubject($this->clinic, 1);
        legacyAnonymize($anonymized['client']);

        $neighbour = legacySubject($this->clinic, 4);
        $stranger = legacySubject(Clinic::factory()->create(), 5);
        $before = [legacyRows($neighbour), legacyRows($stranger)];

        expungeAnonymizedSubjectsMigration()->up();

        expect($before[0])->not->toBeEmpty()
            ->and([legacyRows($neighbour), legacyRows($stranger)])->toBe($before);
    });

    it('o down não lança exceção e não altera o histórico', function (): void {
        $subject = legacySubject($this->clinic);
        legacyAnonymize($subject['client']);
        expungeAnonymizedSubjectsMigration()->up();
        $expunged = legacyRows($subject);

        expungeAnonymizedSubjectsMigration()->down();

        expect(legacyRows($subject))->toBe($expunged);
    });
});
