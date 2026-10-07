<?php

declare(strict_types=1);

use App\Models\Appointment;
use App\Models\ClientAlert;
use App\Models\ClientDocument;
use App\Models\ClientNote;
use App\Models\ClinicalRecordPhoto;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

function loggedAttributesOf(Model $model): array
{
    $options = $model->getActivitylogOptions();

    return array_values(array_unique([
        ...$options->logAttributes,
        ...($options->logFillable ? $model->getFillable() : []),
    ]));
}

it('classifica como PII ou não-PII todo atributo que o :dataset grava no activity_log', function (string $model, array $pii, array $notPii): void {
    expect($model::make()->getActivitylogOptions()->logUnguarded)->toBeFalse()
        ->and(loggedAttributesOf($model::make()))->toEqualCanonicalizing(
            [...$pii, ...$notPii],
            "A lista de atributos logados de {$model} mudou. Classifique cada atributo novo como PII ou não-PII neste teste; "
            .'se for PII, ele também precisa entrar no expurgo do PrivacyAuditRepository, senão sobrevive à anonimização no activity_log.',
        );
})->with([
    'User' => [User::class, ['name', 'email', 'pending_email', 'cpf', 'phone', 'birth_date', 'gender', 'guardian_name', 'guardian_cpf'], ['clinic_id', 'is_active', 'is_vip', 'anonymized_at', 'login_locked_at']],
    'ClientDocument' => [ClientDocument::class, ['name'], ['client_id', 'category']],
    'ClinicalRecordPhoto' => [ClinicalRecordPhoto::class, ['original_name'], ['clinical_record_id', 'type']],
    'ClientNote' => [ClientNote::class, ['content'], ['clinic_id', 'client_id', 'author_id']],
    'ClientAlert' => [ClientAlert::class, ['description'], ['clinic_id', 'client_id', 'type']],
    'Appointment' => [Appointment::class, ['cancellation_reason'], ['status', 'starts_at', 'ends_at', 'professional_id', 'procedure_id', 'room_id', 'equipment_id', 'price', 'review_reason', 'cancelled_at', 'late_cancellation']],
]);
