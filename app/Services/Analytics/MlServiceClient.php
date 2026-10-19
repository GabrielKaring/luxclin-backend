<?php

declare(strict_types=1);

namespace App\Services\Analytics;

use App\DTOs\Analytics\RecommendationEvidenceData;
use App\Enums\AgeBand;
use App\Exceptions\MlServiceUnavailableException;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * Consulta ao serviço de ML: credencial, tenant, tempo limite e tradução de erro, mais as partes do
 * contrato de resposta que as rotas de recomendação têm em comum.
 */
abstract class MlServiceClient
{
    private const DATE_FORMAT = 'Y-m-d';

    /**
     * Corpo decodificado da resposta 200, ou `null` para o 404 do serviço de ML. A rota vai
     * para o log como template, sem os parâmetros.
     *
     * @param  array<string, string>  $query
     * @param  array<string, string>  $parameters
     * @return array<mixed>|null
     */
    protected function get(string $route, string $clinicId, array $query = [], array $parameters = []): ?array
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
                ->withUrlParameters($parameters)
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
    protected function ensureShape(string $route, array $body, array $rules): void
    {
        if (Validator::make($body, $rules)->fails()) {
            throw MlServiceUnavailableException::malformedBody($route);
        }
    }

    /**
     * Data de corte, versão das features e do modelo, e o aviso de amostra pequena.
     *
     * @return array<string, mixed>
     */
    protected function resultIdentityRules(): array
    {
        return [
            'feature_date' => ['required', $this->dateRule()],
            'feature_version' => ['required', 'string'],
            'model_version' => ['required', 'string'],
            'low_confidence' => ['required', 'boolean:strict'],
        ];
    }

    /**
     * A paciente pedida e a faixa em que ela foi servida, nula quando nenhuma faixa foi.
     *
     * @return array<string, mixed>
     */
    protected function patientRules(string $clientId): array
    {
        return [
            'client_id' => ['required', 'string', Rule::in([$clientId])],
            'age_band' => ['present', 'nullable', 'string', Rule::in(AgeBand::recommendableLabels())],
            'missing_age' => ['required', 'boolean:strict'],
            'below_minimum_age' => ['required', 'boolean:strict'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function evidenceRules(string $path): array
    {
        return [
            $path => ['required', 'array'],
            "{$path}.share_percent" => ['required', 'numeric:strict', 'between:0,100'],
            "{$path}.sample_size" => ['required', 'integer:strict', 'min:0'],
            "{$path}.summary" => ['required', 'string'],
        ];
    }

    protected function dateRule(): string
    {
        return 'date_format:'.self::DATE_FORMAT;
    }

    protected function date(string $value): CarbonImmutable
    {
        return CarbonImmutable::createFromFormat(self::DATE_FORMAT, $value)->startOfDay();
    }

    protected function servedAgeBand(?string $label, string $route): ?AgeBand
    {
        if ($label === null) {
            return null;
        }

        return AgeBand::fromLabel($label) ?? throw MlServiceUnavailableException::malformedBody($route);
    }

    /**
     * @param  array<string, mixed>  $evidence
     */
    protected function evidence(array $evidence): RecommendationEvidenceData
    {
        return new RecommendationEvidenceData(
            sharePercent: (float) $evidence['share_percent'],
            sampleSize: $evidence['sample_size'],
            summary: $evidence['summary'],
        );
    }
}
