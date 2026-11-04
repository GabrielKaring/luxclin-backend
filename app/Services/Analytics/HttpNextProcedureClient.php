<?php

declare(strict_types=1);

namespace App\Services\Analytics;

use App\DTOs\Analytics\LastProcedureData;
use App\DTOs\Analytics\NextProcedureRuleData;
use App\DTOs\Analytics\NextProcedureSuggestionData;
use App\DTOs\Analytics\PatientNextProcedureData;
use App\DTOs\Analytics\ProcedureRulesData;
use App\Enums\AgeBand;
use App\Enums\NextProcedureWindowStatus;
use App\Services\Analytics\Contracts\NextProcedureClientInterface;
use Illuminate\Validation\Rule;

class HttpNextProcedureClient extends MlServiceClient implements NextProcedureClientInterface
{
    private const PROCEDURE_ROUTE = '/api/ml/next-procedure';

    private const CLIENT_ROUTE = '/api/ml/next-procedure/{client_id}';

    /**
     * A faixa servida é a pedida ou nula, quando o serviço de ML recai no geral da clínica; o
     * `cohort_size` vem nulo abaixo do piso de divulgação e é repassado assim.
     */
    public function forProcedure(string $clinicId, string $procedureId, AgeBand $band): ?ProcedureRulesData
    {
        $body = $this->get(self::PROCEDURE_ROUTE, $clinicId, [
            'procedure_id' => $procedureId,
            'age_band' => $band->label(),
        ]);

        if ($body === null) {
            return null;
        }

        $this->ensureShape(self::PROCEDURE_ROUTE, $body, [
            'procedure_id' => ['required', 'string', Rule::in([$procedureId])],
            'procedure_name' => ['required', 'string'],
            'age_band' => ['present', 'nullable', 'string', Rule::in([$band->label()])],
            'horizon_days' => ['required', 'integer:strict', 'min:1'],
            'cohort_size' => ['present', 'nullable', 'integer:strict', 'min:0'],
            ...$this->resultIdentityRules(),
            'rules' => ['present', 'list'],
            'rules.*' => ['array'],
            'rules.*.procedure_id' => ['required', 'string'],
            'rules.*.procedure_name' => ['required', 'string'],
            'rules.*.support_count' => ['required', 'integer:strict', 'min:0'],
            'rules.*.confidence' => ['required', 'numeric:strict', 'between:0,1'],
            'rules.*.lift' => ['present', 'nullable', 'numeric:strict', 'min:0'],
            'rules.*.days_p25' => ['required', 'numeric:strict', 'min:0'],
            'rules.*.days_median' => ['required', 'numeric:strict', 'min:0'],
            'rules.*.days_p75' => ['required', 'numeric:strict', 'min:0'],
            ...$this->evidenceRules('rules.*.evidence'),
        ]);

        return new ProcedureRulesData(
            procedureId: $procedureId,
            procedureName: $body['procedure_name'],
            ageBand: $this->servedAgeBand($body['age_band'], self::PROCEDURE_ROUTE),
            featureDate: $this->date($body['feature_date']),
            featureVersion: $body['feature_version'],
            modelVersion: $body['model_version'],
            horizonDays: $body['horizon_days'],
            cohortSize: $body['cohort_size'],
            lowConfidence: $body['low_confidence'],
            rules: array_map($this->rule(...), $body['rules']),
        );
    }

    public function forClient(string $clinicId, string $clientId): ?PatientNextProcedureData
    {
        $body = $this->get(self::CLIENT_ROUTE, $clinicId, parameters: ['client_id' => $clientId]);

        if ($body === null) {
            return null;
        }

        $this->ensureShape(self::CLIENT_ROUTE, $body, [
            ...$this->patientRules($clientId),
            ...$this->resultIdentityRules(),
            'last_procedure' => ['present', 'nullable', 'array'],
            ...(is_array($body['last_procedure'] ?? null) ? $this->lastProcedureRules() : []),
            'suggestions' => ['present', 'list'],
            'suggestions.*' => ['array'],
            'suggestions.*.procedure_id' => ['required', 'string'],
            'suggestions.*.procedure_name' => ['required', 'string'],
            'suggestions.*.confidence' => ['required', 'numeric:strict', 'between:0,1'],
            'suggestions.*.lift' => ['present', 'nullable', 'numeric:strict', 'min:0'],
            'suggestions.*.expected_from' => ['required', $this->dateRule()],
            'suggestions.*.expected_on' => ['required', $this->dateRule()],
            'suggestions.*.expected_to' => ['required', $this->dateRule()],
            'suggestions.*.window_status' => ['required', 'string', Rule::enum(NextProcedureWindowStatus::class)],
            'suggestions.*.age_band' => ['sometimes', 'nullable', 'string', Rule::in(is_string($body['age_band'] ?? null) ? [$body['age_band']] : [])],
            ...$this->evidenceRules('suggestions.*.evidence'),
        ]);

        return new PatientNextProcedureData(
            clientId: $clientId,
            featureDate: $this->date($body['feature_date']),
            featureVersion: $body['feature_version'],
            modelVersion: $body['model_version'],
            ageBand: $this->servedAgeBand($body['age_band'], self::CLIENT_ROUTE),
            missingAge: $body['missing_age'],
            belowMinimumAge: $body['below_minimum_age'],
            lowConfidence: $body['low_confidence'],
            lastProcedure: $this->lastProcedure($body['last_procedure']),
            suggestions: array_map($this->suggestion(...), $body['suggestions']),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function lastProcedureRules(): array
    {
        return [
            'last_procedure.procedure_id' => ['required', 'string'],
            'last_procedure.procedure_name' => ['present', 'nullable', 'string'],
            'last_procedure.days_since' => ['required', 'integer:strict', 'min:0'],
        ];
    }

    /**
     * @param  array<string, mixed>  $item
     */
    private function rule(array $item): NextProcedureRuleData
    {
        return new NextProcedureRuleData(
            procedureId: $item['procedure_id'],
            procedureName: $item['procedure_name'],
            supportCount: $item['support_count'],
            confidence: (float) $item['confidence'],
            lift: $item['lift'] === null ? null : (float) $item['lift'],
            daysP25: (float) $item['days_p25'],
            daysMedian: (float) $item['days_median'],
            daysP75: (float) $item['days_p75'],
            evidence: $this->evidence($item['evidence']),
        );
    }

    /**
     * @param  array<string, mixed>|null  $item
     */
    private function lastProcedure(?array $item): ?LastProcedureData
    {
        if ($item === null) {
            return null;
        }

        return new LastProcedureData(
            procedureId: $item['procedure_id'],
            procedureName: $item['procedure_name'],
            daysSince: $item['days_since'],
        );
    }

    /**
     * A faixa servida quando a sugestão vem dela, nula quando vem do geral da clínica; a resposta da
     * 0.1.0 não traz o campo e cai no nulo.
     *
     * @param  array<string, mixed>  $item
     */
    private function suggestion(array $item): NextProcedureSuggestionData
    {
        return new NextProcedureSuggestionData(
            procedureId: $item['procedure_id'],
            procedureName: $item['procedure_name'],
            confidence: (float) $item['confidence'],
            lift: $item['lift'] === null ? null : (float) $item['lift'],
            expectedFrom: $this->date($item['expected_from']),
            expectedOn: $this->date($item['expected_on']),
            expectedTo: $this->date($item['expected_to']),
            windowStatus: NextProcedureWindowStatus::from($item['window_status']),
            ageBand: $this->servedAgeBand($item['age_band'] ?? null, self::CLIENT_ROUTE),
            evidence: $this->evidence($item['evidence']),
        );
    }
}
