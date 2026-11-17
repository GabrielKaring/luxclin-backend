<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\Enums\ActivityLogEvent;
use App\Enums\ActivityLogName;
use App\Enums\PrivacyActivity;
use App\Models\Appointment;
use App\Models\ClientAlert;
use App\Models\ClientDocument;
use App\Models\ClientNote;
use App\Models\ClinicalRecord;
use App\Models\ClinicalRecordPhoto;
use App\Models\DataSubjectRequest;
use App\Models\PortalLinkRequest;
use App\Models\User;
use App\Repositories\Contracts\PrivacyAuditRepositoryInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Spatie\Activitylog\Models\Activity;

class PrivacyAuditRepository implements PrivacyAuditRepositoryInterface
{
    private const USER_PII_KEYS = [
        'name',
        'email',
        'pending_email',
        'cpf',
        'phone',
        'birth_date',
        'gender',
        'guardian_name',
        'guardian_cpf',
    ];

    private const CLIENT_LINKED_PII_KEYS = [
        ClientDocument::class => ['name'],
        ClientNote::class => ['content'],
        ClientAlert::class => ['description'],
        DataSubjectRequest::class => ['notes'],
        PortalLinkRequest::class => ['name', 'email', 'phone'],
    ];

    private const PHOTO_PII_KEYS = ['original_name'];

    private const APPOINTMENT_PII_KEYS = ['cancellation_reason'];

    public function recordAnonymization(User $subject, User $actor, DataSubjectRequest $request): void
    {
        activity()
            ->useLog(ActivityLogName::Privacy->value)
            ->performedOn($subject)
            ->causedBy($actor)
            ->withProperties(['data_subject_request_id' => $request->id])
            ->log(PrivacyActivity::SubjectAnonymized->value);
    }

    public function expungeSubjectPii(User $subject): void
    {
        $this->expunge(
            Activity::query()
                ->where('subject_type', $subject->getMorphClass())
                ->where('subject_id', $subject->id),
            self::USER_PII_KEYS,
        );

        foreach (self::CLIENT_LINKED_PII_KEYS as $model => $keys) {
            $this->expunge(
                $this->logsOfSubjectsLinkedBy((new $model)->getMorphClass(), 'client_id', [$subject->id]),
                $keys,
            );
        }

        $this->expunge(
            $this->logsOfSubjectsLinkedBy(
                (new ClinicalRecordPhoto)->getMorphClass(),
                'clinical_record_id',
                ClinicalRecord::ofClientWithTrashed($subject->id)->pluck('id')->all(),
            ),
            self::PHOTO_PII_KEYS,
        );

        $this->expunge(
            Activity::query()
                ->where('subject_type', (new Appointment)->getMorphClass())
                ->whereIn('subject_id', Appointment::query()
                    ->withoutGlobalScope('tenant')
                    ->withTrashed()
                    ->where('client_id', $subject->id)
                    ->select('id')),
            self::APPOINTMENT_PII_KEYS,
        );
    }

    /**
     * @param  list<string>  $values
     */
    private function logsOfSubjectsLinkedBy(string $subjectType, string $key, array $values): Builder
    {
        return Activity::query()
            ->where('subject_type', $subjectType)
            ->whereIn('subject_id', Activity::query()
                ->select('subject_id')
                ->where('subject_type', $subjectType)
                ->whereIn('event', [ActivityLogEvent::Created->value, ActivityLogEvent::Deleted->value])
                ->where(fn (Builder $linked): Builder => $linked
                    ->whereIn("properties->attributes->{$key}", $values)
                    ->orWhereIn("properties->old->{$key}", $values)));
    }

    /**
     * @param  list<string>  $keys
     */
    private function expunge(Builder $logs, array $keys): void
    {
        foreach ($logs->lazyById() as $activity) {
            $properties = $activity->properties->toArray();
            $expunged = $properties;

            foreach (['old', 'attributes'] as $section) {
                if (is_array($expunged[$section] ?? null)) {
                    $expunged[$section] = Arr::except($expunged[$section], $keys);
                }
            }

            if ($expunged !== $properties) {
                $activity->properties = collect($expunged);
                $activity->save();
            }
        }
    }
}
