<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\Clinic;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Configuração de funcionamento da clínica.
 *
 * `opening_time` e `closing_time` são a janela padrão da clínica — a que semeia
 * a grade de uma clínica nova e a que a tela de configuração ainda edita. Quem
 * decide se um dia é atendido, e em qual janela, é o `business_hours`.
 *
 * @mixin Clinic
 */
class ClinicSettingsResource extends JsonResource
{
    /**
     * Quantos agendamentos o salvamento marcou para revisão, por dia.
     *
     * Só a resposta de quem salvou carrega isso: é o efeito daquele salvamento,
     * e não uma propriedade da clínica que a consulta devesse devolver.
     *
     * @var list<array{weekday: int, count: int}>|null
     */
    private ?array $flaggedForReview = null;

    /**
     * @param  list<array{weekday: int, count: int}>  $flagged
     */
    public function withFlaggedForReview(array $flagged): self
    {
        $this->flaggedForReview = $flagged;

        return $this;
    }

    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'legal_name' => $this->legal_name,
            'document' => $this->document,
            'email' => $this->email,
            'phone' => $this->phone,
            'address' => [
                'zip_code' => $this->zip_code,
                'street' => $this->street,
                'number' => $this->number,
                'complement' => $this->complement,
                'district' => $this->district,
                'city' => $this->city,
                'state' => $this->state,
            ],
            'timezone' => $this->timezone,
            'opening_time' => substr((string) $this->opening_time, 0, 5),
            'closing_time' => substr((string) $this->closing_time, 0, 5),
            'uses_commission' => $this->uses_commission,
            'notifications' => [
                'appointment_reminder' => $this->notify_appointment_reminder,
                'appointment_confirmation' => $this->notify_appointment_confirmation,
                'schedule_review' => $this->notify_schedule_review,
            ],
            'business_hours' => ClinicBusinessHourResource::collection($this->businessHours),
            ...($this->flaggedForReview === null ? [] : ['flagged_for_review' => $this->flaggedForReview]),
        ];
    }
}
