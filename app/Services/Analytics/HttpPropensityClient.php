<?php

declare(strict_types=1);

namespace App\Services\Analytics;

use App\DTOs\Analytics\AgeBandRecommendationData;
use App\DTOs\Analytics\ClientRecommendationData;
use App\DTOs\Analytics\ProcedureRecommendationData;
use App\Enums\AgeBand;
use App\Services\Analytics\Contracts\PropensityClientInterface;
use Illuminate\Validation\Rule;

class HttpPropensityClient extends MlServiceClient implements PropensityClientInterface
{
    private const AGE_BAND_ROUTE = '/api/ml/procedure-propensity';

    private const CLIENT_ROUTE = '/api/ml/procedure-propensity/{client_id}';

    public function forAgeBand(string $clinicId, AgeBand $band): ?AgeBandRecommendationData
    {
        $body = $this->get(self::AGE_BAND_ROUTE, $clinicId, ['age_band' => $band->label()]);

        if ($body === null) {
            return null;
        }

        $this->ensureShape(self::AGE_BAND_ROUTE, $body, [
            'age_band' => ['required', 'string', Rule::in([$band->label()])],
            ...$this->resultRules(),
        ]);

        return new AgeBandRecommendationData(
            ageBand: $band,
            featureDate: $this->date($body['feature_date']),
            featureVersion: $body['feature_version'],
            modelVersion: $body['model_version'],
            lowConfidence: $body['low_confidence'],
            recommendations: $this->recommendations($body['recommendations']),
        );
    }

    public function forClient(string $clinicId, string $clientId): ?ClientRecommendationData
    {
        $body = $this->get(self::CLIENT_ROUTE, $clinicId, parameters: ['client_id' => $clientId]);

        if ($body === null) {
            return null;
        }

        $this->ensureShape(self::CLIENT_ROUTE, $body, [
            ...$this->patientRules($clientId),
            ...$this->resultRules(),
        ]);

        return new ClientRecommendationData(
            clientId: $clientId,
            featureDate: $this->date($body['feature_date']),
            featureVersion: $body['feature_version'],
            modelVersion: $body['model_version'],
            ageBand: $this->servedAgeBand($body['age_band'], self::CLIENT_ROUTE),
            missingAge: $body['missing_age'],
            belowMinimumAge: $body['below_minimum_age'],
            lowConfidence: $body['low_confidence'],
            recommendations: $this->recommendations($body['recommendations']),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function resultRules(): array
    {
        return [
            ...$this->resultIdentityRules(),
            'recommendations' => ['present', 'list'],
            'recommendations.*' => ['array'],
            'recommendations.*.procedure_id' => ['required', 'string'],
            'recommendations.*.procedure_name' => ['required', 'string'],
            'recommendations.*.propensity_score' => ['required', 'numeric:strict', 'between:0,1'],
            ...$this->evidenceRules('recommendations.*.evidence'),
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @return list<ProcedureRecommendationData>
     */
    private function recommendations(array $items): array
    {
        return array_map(
            fn (array $item): ProcedureRecommendationData => new ProcedureRecommendationData(
                procedureId: $item['procedure_id'],
                procedureName: $item['procedure_name'],
                propensityScore: (float) $item['propensity_score'],
                evidence: $this->evidence($item['evidence']),
            ),
            $items,
        );
    }
}
