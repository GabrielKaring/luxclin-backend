<?php

declare(strict_types=1);

namespace App\Services\Analytics;

use App\DTOs\Analytics\AgeBandRecommendationData;
use App\DTOs\Analytics\ProcedureRecommendationData;
use App\DTOs\Analytics\RecommendationEvidenceData;
use App\Enums\AgeBand;
use App\Exceptions\MlServiceUnavailableException;
use App\Services\Analytics\Contracts\PropensityClientInterface;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class HttpPropensityClient implements PropensityClientInterface
{
    private const AGE_BAND_ROUTE = '/api/ml/procedure-propensity';

    private const FEATURE_DATE_FORMAT = 'Y-m-d';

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
            featureDate: $this->featureDate($body),
            featureVersion: $body['feature_version'],
            modelVersion: $body['model_version'],
            lowConfidence: $body['low_confidence'],
            recommendations: $this->recommendations($body['recommendations']),
        );
    }

    /**
     * Corpo decodificado da resposta 200, ou `null` para o 404 do serviço de ML.
     *
     * @param  array<string, string>  $query
     * @return array<mixed>|null
     */
    private function get(string $route, string $clinicId, array $query): ?array
    {
        $url = (string) config('services.ml_service.url');
        $token = (string) config('services.ml_service.token');

        if ($url === '' || $token === '') {
            throw MlServiceUnavailableException::notConfigured($route);
        }

        $timeout = (int) config('services.ml_service.timeout');

        try {
            $response = Http::baseUrl($url)
                ->withToken($token)
                ->withHeaders(['X-Tenant-Id' => $clinicId])
                ->acceptJson()
                ->withoutRedirecting()
                ->connectTimeout($timeout)
                ->timeout($timeout)
                ->get($route, $query);
        } catch (ConnectionException) {
            throw MlServiceUnavailableException::unreachable($route);
        }

        if ($response->notFound()) {
            return null;
        }

        if ($response->status() !== 200) {
            throw MlServiceUnavailableException::respondedWith($response->status(), $route);
        }

        $body = $response->json();

        if (! is_array($body)) {
            throw MlServiceUnavailableException::malformedBody($route);
        }

        return $body;
    }

    /**
     * @param  array<mixed>  $body
     * @param  array<string, mixed>  $rules
     */
    private function ensureShape(string $route, array $body, array $rules): void
    {
        if (Validator::make($body, $rules)->fails()) {
            throw MlServiceUnavailableException::malformedBody($route);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function resultRules(): array
    {
        return [
            'feature_date' => ['required', 'date_format:'.self::FEATURE_DATE_FORMAT],
            'feature_version' => ['required', 'string'],
            'model_version' => ['required', 'string'],
            'low_confidence' => ['required', 'boolean:strict'],
            'recommendations' => ['present', 'list'],
            'recommendations.*' => ['array'],
            'recommendations.*.procedure_id' => ['required', 'string'],
            'recommendations.*.procedure_name' => ['required', 'string'],
            'recommendations.*.propensity_score' => ['required', 'numeric:strict', 'between:0,1'],
            'recommendations.*.evidence' => ['required', 'array'],
            'recommendations.*.evidence.share_percent' => ['required', 'numeric:strict', 'between:0,100'],
            'recommendations.*.evidence.sample_size' => ['required', 'integer:strict', 'min:0'],
            'recommendations.*.evidence.summary' => ['required', 'string'],
        ];
    }

    /**
     * @param  array<mixed>  $body
     */
    private function featureDate(array $body): CarbonImmutable
    {
        return CarbonImmutable::createFromFormat(self::FEATURE_DATE_FORMAT, $body['feature_date'])->startOfDay();
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @return list<ProcedureRecommendationData>
     */
    private function recommendations(array $items): array
    {
        return array_map(
            static fn (array $item): ProcedureRecommendationData => new ProcedureRecommendationData(
                procedureId: $item['procedure_id'],
                procedureName: $item['procedure_name'],
                propensityScore: (float) $item['propensity_score'],
                evidence: new RecommendationEvidenceData(
                    sharePercent: (float) $item['evidence']['share_percent'],
                    sampleSize: $item['evidence']['sample_size'],
                    summary: $item['evidence']['summary'],
                ),
            ),
            $items,
        );
    }
}
