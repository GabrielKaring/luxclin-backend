<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\Enums\ClinicNotice;
use App\Models\ClinicNoticeMark;
use App\Repositories\Contracts\ClinicNoticeMarkRepositoryInterface;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

class ClinicNoticeMarkRepository implements ClinicNoticeMarkRepositoryInterface
{
    // Enviado, pendente de nova tentativa ou abandonado: o aviso de prazo não sai por cima de nenhum deles.
    public function exists(string $clinicId, ClinicNotice $notice, string $cycleKey): bool
    {
        return $this->of($clinicId, $notice, $cycleKey)->exists();
    }

    public function sent(string $clinicId, ClinicNotice $notice, string $cycleKey): bool
    {
        return $this->of($clinicId, $notice, $cycleKey)->whereNotNull('sent_at')->exists();
    }

    // Havendo pendente, ele vira enviado e perde o payload, que só servia para a nova tentativa.
    // Não havendo, duas gravações do mesmo aviso no mesmo ciclo ficam numa só pelo índice único,
    // e o falso diz que outra chegou antes.
    public function record(string $clinicId, ClinicNotice $notice, string $cycleKey, int $recipients, bool $sentToAdmin, CarbonInterface $sentAt): bool
    {
        $sent = [
            'recipients' => $recipients,
            'sent_to_admin' => $sentToAdmin,
            'sent_at' => $sentAt,
            'payload' => null,
            'abandoned_at' => null,
        ];

        if ($this->of($clinicId, $notice, $cycleKey)->whereNull('sent_at')->update([...$sent, 'updated_at' => now()]) > 0) {
            return true;
        }

        return $this->insert($clinicId, $notice, $cycleKey, $sent);
    }

    // Null quando o aviso já foi enviado: a tentativa que falhou não tem o que guardar. O evento grava o
    // payload dele no pendente; a nova tentativa ($payload null) e o abandonado ficam com o que já tinham.
    public function recordAttempt(string $clinicId, ClinicNotice $notice, string $cycleKey, ?array $payload, CarbonInterface $at): ?ClinicNoticeMark
    {
        $this->insert($clinicId, $notice, $cycleKey, ['attempts' => 0]);

        $pending = $this->of($clinicId, $notice, $cycleKey)->whereNull('sent_at')->first();

        if ($pending === null) {
            return null;
        }

        $pending->update([
            'attempts' => $pending->attempts + 1,
            'last_attempt_at' => $at,
            ...($payload !== null && $pending->abandoned_at === null ? ['payload' => $payload] : []),
        ]);

        return $pending;
    }

    public function pendingPayload(string $clinicId, ClinicNotice $notice, string $cycleKey): ?array
    {
        return $this->of($clinicId, $notice, $cycleKey)
            ->whereNull('sent_at')
            ->whereNull('abandoned_at')
            ->first()
            ?->payload;
    }

    public function pendingAttemptedBefore(CarbonInterface $before): Collection
    {
        return $this->unscoped()
            ->whereNull('sent_at')
            ->whereNull('abandoned_at')
            ->where('last_attempt_at', '<', $before)
            ->orderBy('last_attempt_at')
            ->get();
    }

    public function abandon(ClinicNoticeMark $mark, CarbonInterface $at): void
    {
        $this->unscoped()->whereKey($mark->id)->whereNull('sent_at')->update(['abandoned_at' => $at, 'updated_at' => now()]);
    }

    // Só o pendente: o enviado e o abandonado ficam, para o marco não sair de novo por cima deles.
    public function release(ClinicNoticeMark $mark): void
    {
        $this->unscoped()->whereKey($mark->id)->whereNull('sent_at')->whereNull('abandoned_at')->delete();
    }

    private function insert(string $clinicId, ClinicNotice $notice, string $cycleKey, array $attributes): bool
    {
        $now = now();

        return $this->unscoped()->insertOrIgnore([
            'id' => (string) Str::uuid7(),
            'clinic_id' => $clinicId,
            'notice' => $notice->value,
            'cycle_key' => $cycleKey,
            ...$attributes,
            'created_at' => $now,
            'updated_at' => $now,
        ]) > 0;
    }

    private function of(string $clinicId, ClinicNotice $notice, string $cycleKey): Builder
    {
        return $this->unscoped()
            ->where('clinic_id', $clinicId)
            ->where('notice', $notice)
            ->where('cycle_key', $cycleKey);
    }

    private function unscoped(): Builder
    {
        return ClinicNoticeMark::query()->withoutGlobalScope('tenant');
    }
}
