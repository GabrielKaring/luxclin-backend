<?php

declare(strict_types=1);

namespace App\Repositories\Contracts;

use App\Models\Clinic;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;

interface ClinicRepositoryInterface
{
    public function find(string $id): ?Clinic;

    /**
     * Indica se a clínica existe e não foi removida. Diferente dos demais
     * recursos, não há tenant a escopar: a clínica é o próprio tenant.
     */
    public function exists(string $id): bool;

    public function findByDocument(string $document): ?Clinic;

    /**
     * Inclui a clínica removida, que continua ocupando o CNPJ no índice único.
     */
    public function findByDocumentIncludingTrashed(string $document): ?Clinic;

    public function findByDocumentForUpdate(string $document): ?Clinic;

    /**
     * Conta também as clínicas removidas: o índice único de `document` as inclui.
     *
     * @param  string|null  $ignoreId  Clínica a desconsiderar (a própria, ao reinformar o CNPJ).
     */
    public function documentExistsIncludingTrashed(string $document, ?string $ignoreId = null): bool;

    public function findForUpdate(string $id): ?Clinic;

    /**
     * @return list<string>
     */
    public function trialIdsEndedBy(CarbonInterface $cutoff): array;

    public function runningTrialIdsEndingBy(CarbonInterface $now, CarbonInterface $cutoff): array;

    /**
     * @return list<string>
     */
    public function expiredTrialIdsAwaitingWarning(CarbonInterface $endedBy): array;

    /**
     * Mesma seleção de `expiredTrialIdsAwaitingWarning`, com as clínicas inteiras.
     *
     * @return Collection<int, Clinic>
     */
    public function expiredTrialsAwaitingWarning(CarbonInterface $endedBy): Collection;

    /**
     * @return list<string>
     */
    public function expiredTrialIdsWarnedBy(CarbonInterface $endedBy, CarbonInterface $warnedBy): array;

    public function idsFollowingSubscription(): array;

    /**
     * @return list<string>
     */
    public function activeIds(): array;

    public function allByName(): Collection;

    /**
     * @return Collection<int, Clinic>
     */
    public function withAppointmentReminderOn(): Collection;

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(array $data): Clinic;

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(Clinic $clinic, array $data): Clinic;

    public function setFinancialModuleSince(Clinic $clinic, ?CarbonInterface $since): Clinic;

    /**
     * Grava só o primeiro salvamento: a marca nunca é sobrescrita.
     */
    public function markSettingsConfirmed(string $id, CarbonInterface $at): void;

    /**
     * Grava só a primeira conclusão e devolve o valor que ficou persistido.
     */
    public function markSetupGuideCompleted(string $id, CarbonInterface $at): ?CarbonInterface;
}
