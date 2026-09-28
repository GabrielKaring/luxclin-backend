<?php

declare(strict_types=1);

use App\Models\Clinic;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

const PROPENSITY_ML_URL = 'http://ml.test';
const PROPENSITY_ML_TOKEN = 'segredo-do-ml-que-nunca-sai';
const PROPENSITY_ROUTE = '/api/v1/analytics/procedure-propensity';

beforeEach(function (): void {
    config([
        'services.ml_service.url' => PROPENSITY_ML_URL,
        'services.ml_service.token' => PROPENSITY_ML_TOKEN,
    ]);
});

function propensityMember(string $role): User
{
    $clinic = Clinic::factory()->create();
    app(PermissionRegistrar::class)->setPermissionsTeamId($clinic->id);

    $user = User::factory()->create(['clinic_id' => $clinic->id, 'is_active' => true]);
    $user->assignRole($role);

    return $user;
}

function mlAgeBandBody(array $overrides = []): array
{
    return array_replace([
        'age_band' => '25-34',
        'clinic_id' => 'clinica-que-o-ml-devolveu',
        'feature_date' => '2026-09-27',
        'feature_version' => 'v2',
        'model_version' => 'age-band-popularity-0.1.0',
        'low_confidence' => false,
        'debug' => ['token' => PROPENSITY_ML_TOKEN],
        'recommendations' => [
            [
                'procedure_id' => '01900000-0000-7000-8000-000000000020',
                'procedure_name' => 'Limpeza de pele',
                'propensity_score' => 0.42,
                'internal_rank' => 1,
                'evidence' => [
                    'share_percent' => 42.0,
                    'sample_size' => 50,
                    'summary' => '42.0% das 50 pacientes de 25-34 anos nesta clínica realizaram Limpeza de pele.',
                    'raw_counts' => [21, 50],
                ],
            ],
        ],
    ], $overrides);
}

function captureLogLines(): Closure
{
    $lines = [];

    Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$lines): void {
        $lines[] = $event->message.' '.json_encode(Arr::except($event->context, 'exception')).' '.($event->context['exception'] ?? '');
    });

    return function () use (&$lines): string {
        return implode("\n", $lines);
    };
}

describe('GET /api/v1/analytics/procedure-propensity', function (): void {
    it('entrega a admin e owner só os campos declarados da recomendação da faixa', function (string $role): void {
        Http::fake(['ml.test/*' => Http::response(mlAgeBandBody())]);
        Passport::actingAs(propensityMember($role));

        $this->getJson(PROPENSITY_ROUTE.'?age_band=25-34')
            ->assertOk()
            ->assertExactJson(['data' => [
                'age_band' => '25-34',
                'feature_date' => '2026-09-27',
                'feature_version' => 'v2',
                'model_version' => 'age-band-popularity-0.1.0',
                'low_confidence' => false,
                'recommendations' => [
                    [
                        'procedure_id' => '01900000-0000-7000-8000-000000000020',
                        'procedure_name' => 'Limpeza de pele',
                        'propensity_score' => 0.42,
                        'evidence' => [
                            'share_percent' => 42.0,
                            'sample_size' => 50,
                            'summary' => '42.0% das 50 pacientes de 25-34 anos nesta clínica realizaram Limpeza de pele.',
                        ],
                    ],
                ],
            ]]);
    })->with(['admin', 'owner']);

    it('responde 200 com lista vazia quando o ML não tem procedimento a recomendar', function (): void {
        Http::fake(['ml.test/*' => Http::response(mlAgeBandBody(['low_confidence' => true, 'recommendations' => []]))]);
        Passport::actingAs(propensityMember('admin'));

        $this->getJson(PROPENSITY_ROUTE.'?age_band=25-34')
            ->assertOk()
            ->assertJsonPath('data.low_confidence', true)
            ->assertJsonPath('data.recommendations', []);
    });

    it('recusa quem não é admin nem owner sem chamar o ML', function (string $role): void {
        Http::fake();
        Passport::actingAs(propensityMember($role));

        $this->getJson(PROPENSITY_ROUTE.'?age_band=25-34')->assertForbidden();

        Http::assertNothingSent();
    })->with(['professional', 'receptionist', 'client']);

    it('exige autenticação sem chamar o ML', function (): void {
        Http::fake();

        $this->getJson(PROPENSITY_ROUTE.'?age_band=25-34')->assertUnauthorized();

        Http::assertNothingSent();
    });

    it('chama o ML com o token e a clínica do usuário autenticado, ignorando o X-Tenant-Id enviado', function (): void {
        Http::fake(['ml.test/*' => Http::response(mlAgeBandBody(['age_band' => '65+']))]);
        $user = propensityMember('owner');
        $otherClinic = Clinic::factory()->create();
        Passport::actingAs($user);

        $this->getJson(PROPENSITY_ROUTE.'?age_band='.urlencode('65+'), ['X-Tenant-Id' => $otherClinic->id])
            ->assertOk();

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'GET'
            && $request->url() === PROPENSITY_ML_URL.'/api/ml/procedure-propensity?age_band='.urlencode('65+')
            && $request->header('Authorization') === ['Bearer '.PROPENSITY_ML_TOKEN]
            && $request->header('X-Tenant-Id') === [$user->clinic_id]);
    });

    it('recusa age_band fora das faixas recomendáveis com 422 sem chamar o ML', function (string $query): void {
        Http::fake();
        Passport::actingAs(propensityMember('admin'));

        $this->getJson(PROPENSITY_ROUTE.$query)
            ->assertUnprocessable()
            ->assertJsonPath('code', 'VALIDATION_ERROR')
            ->assertJsonValidationErrorFor('age_band', 'details');

        Http::assertNothingSent();
    })->with([
        'ausente' => [''],
        'menor de idade' => ['?age_band=0-17'],
        'desconhecida' => ['?age_band=20-29'],
        'em array' => ['?age_band[]=25-34'],
    ]);

    it('traduz o 404 do ML para NOT_FOUND', function (): void {
        Http::fake(['ml.test/*' => Http::response(['detail' => PROPENSITY_ML_TOKEN], 404)]);
        Passport::actingAs(propensityMember('admin'));

        $this->getJson(PROPENSITY_ROUTE.'?age_band=25-34')
            ->assertNotFound()
            ->assertExactJson(['error' => true, 'code' => 'NOT_FOUND', 'message' => 'Recurso não encontrado.']);
    });

    it('responde SERVICE_UNAVAILABLE sem repassar o corpo do ML nem vazar o token', function (Closure $stub): void {
        Http::fake(['ml.test/*' => $stub]);
        $logged = captureLogLines();
        Passport::actingAs(propensityMember('admin'));

        $response = $this->getJson(PROPENSITY_ROUTE.'?age_band=25-34')
            ->assertStatus(503)
            ->assertExactJson([
                'error' => true,
                'code' => 'SERVICE_UNAVAILABLE',
                'message' => 'O serviço de recomendação está indisponível. Tente novamente em instantes.',
            ]);

        expect($response->getContent())->not->toContain(PROPENSITY_ML_TOKEN)
            ->and($logged())->not->toContain(PROPENSITY_ML_TOKEN);
    })->with([
        'ML responde 400' => fn () => fn () => Http::response(['detail' => PROPENSITY_ML_TOKEN], 400),
        'ML responde 401' => fn () => fn () => Http::response(['detail' => PROPENSITY_ML_TOKEN], 401),
        'ML responde 500' => fn () => fn () => Http::response(['detail' => PROPENSITY_ML_TOKEN], 500),
        'ML responde 502' => fn () => fn () => Http::response('bad gateway', 502),
        'ML responde 503' => fn () => fn () => Http::response(['detail' => PROPENSITY_ML_TOKEN], 503),
        'ML responde 504' => fn () => fn () => Http::response('gateway timeout', 504),
        'conexão falha' => fn () => fn () => throw new ConnectionException('cURL error 28: timed out'),
        'corpo não é JSON' => fn () => fn () => Http::response('<html>'.PROPENSITY_ML_TOKEN.'</html>', 200),
        'campo obrigatório faltando' => fn () => fn () => Http::response(array_diff_key(mlAgeBandBody(), ['model_version' => true])),
        'faixa diferente da pedida' => fn () => fn () => Http::response(mlAgeBandBody(['age_band' => '35-44'])),
        'booleano como inteiro' => fn () => fn () => Http::response(mlAgeBandBody(['low_confidence' => 0])),
        'score como string' => fn () => fn () => Http::response(mlAgeBandBody(['recommendations' => [
            array_replace(mlAgeBandBody()['recommendations'][0], ['propensity_score' => '0.42']),
        ]])),
    ]);

    it('registra no log o status e a rota da falha do ML', function (): void {
        Http::fake(['ml.test/*' => Http::response(['detail' => 'token inválido'], 401)]);
        $logged = captureLogLines();
        Passport::actingAs(propensityMember('admin'));

        $this->getJson(PROPENSITY_ROUTE.'?age_band=25-34')->assertStatus(503);

        expect($logged())->toContain('"status":401')
            ->toContain('/api/ml/procedure-propensity');
    });

    it('responde SERVICE_UNAVAILABLE sem chamar o ML quando url ou token não estão configurados', function (string $key): void {
        config(["services.ml_service.{$key}" => '']);
        Http::fake();
        Passport::actingAs(propensityMember('admin'));

        $response = $this->getJson(PROPENSITY_ROUTE.'?age_band=25-34')
            ->assertStatus(503)
            ->assertJsonPath('code', 'SERVICE_UNAVAILABLE');

        expect($response->getContent())->not->toContain(PROPENSITY_ML_TOKEN);
        Http::assertNothingSent();
    })->with(['url', 'token']);

    it('não segue redirect do ML e responde SERVICE_UNAVAILABLE', function (): void {
        Http::fake([
            'ml.test/api/ml/*' => Http::response('', 302, ['Location' => PROPENSITY_ML_URL.'/desvio']),
            'ml.test/desvio' => Http::response(mlAgeBandBody()),
        ]);
        Passport::actingAs(propensityMember('admin'));

        $this->getJson(PROPENSITY_ROUTE.'?age_band=25-34')
            ->assertStatus(503)
            ->assertJsonPath('code', 'SERVICE_UNAVAILABLE');

        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '/desvio'));
    });
});
