<?php

declare(strict_types=1);

use App\Models\Clinic;
use App\Models\Procedure;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

const NEXT_PROCEDURE_ML_URL = 'http://ml.test';
const NEXT_PROCEDURE_ML_TOKEN = 'segredo-do-ml-de-proximos-procedimentos';
const NEXT_PROCEDURE_FOREIGN_PROCEDURE_MESSAGE = 'O registro informado não pertence à sua clínica.';

beforeEach(function (): void {
    config([
        'services.ml_service.url' => NEXT_PROCEDURE_ML_URL,
        'services.ml_service.token' => NEXT_PROCEDURE_ML_TOKEN,
    ]);
});

function nextProcedurePatientOf(User $member, string $role = 'client'): User
{
    app(PermissionRegistrar::class)->setPermissionsTeamId($member->clinic_id);

    $patient = User::factory()->create(['clinic_id' => $member->clinic_id, 'is_active' => true]);
    $patient->assignRole($role);

    return $patient;
}

function nextProcedureProcedureOf(User $member): Procedure
{
    return Procedure::factory()->create(['clinic_id' => $member->clinic_id]);
}

function nextProcedureEvidence(): array
{
    return [
        'share_percent' => 40.0,
        'sample_size' => 25,
        'summary' => 'De 25 pacientes de 25-34 anos que fizeram Limpeza de pele nesta clínica e voltaram, 40.0% fizeram Peeling no atendimento seguinte, em cerca de 30 dias.',
    ];
}

function mlProcedureRulesBody(string $procedureId, array $overrides = []): array
{
    return array_replace([
        'tenant_id' => 'clinica-que-o-ml-devolveu',
        'procedure_id' => $procedureId,
        'procedure_name' => 'Limpeza de pele',
        'age_band' => '25-34',
        'feature_date' => '2026-09-27',
        'feature_version' => 'v2',
        'model_version' => 'age-band-sequence-0.1.0',
        'horizon_days' => 180,
        'cohort_size' => 25,
        'band_size' => 60,
        'low_confidence' => false,
        'debug' => ['token' => NEXT_PROCEDURE_ML_TOKEN],
        'rules' => [
            [
                'procedure_id' => '01900000-0000-7000-8000-000000000021',
                'procedure_name' => 'Peeling',
                'support_count' => 10,
                'patients_count' => 10,
                'confidence' => 0.4,
                'lift' => 1.6,
                'days_p25' => 21.0,
                'days_median' => 30.0,
                'days_p75' => 45.5,
                'evidence' => [...nextProcedureEvidence(), 'raw_counts' => [10, 25]],
            ],
            [
                'procedure_id' => '01900000-0000-7000-8000-000000000022',
                'procedure_name' => 'Hidratação facial',
                'support_count' => 5,
                'patients_count' => 5,
                'confidence' => 0.2,
                'lift' => null,
                'days_p25' => 60.0,
                'days_median' => 90.0,
                'days_p75' => 120.0,
                'evidence' => nextProcedureEvidence(),
            ],
        ],
    ], $overrides);
}

function mlPatientNextProcedureBody(string $clientId, array $overrides = []): array
{
    return array_replace([
        'client_id' => $clientId,
        'tenant_id' => 'clinica-que-o-ml-devolveu',
        'feature_date' => '2026-09-27',
        'feature_version' => 'v2',
        'model_version' => 'age-band-sequence-0.1.0',
        'age_band' => '25-34',
        'missing_age' => false,
        'below_minimum_age' => false,
        'low_confidence' => false,
        'birth_date' => '1995-04-12',
        'last_procedure' => [
            'procedure_id' => '01900000-0000-7000-8000-000000000020',
            'procedure_name' => null,
            'days_since' => 25,
            'appointment_id' => '01900000-0000-7000-8000-000000000099',
        ],
        'suggestions' => [
            [
                'procedure_id' => '01900000-0000-7000-8000-000000000021',
                'procedure_name' => 'Peeling',
                'confidence' => 0.4,
                'lift' => null,
                'expected_from' => '2026-09-23',
                'expected_on' => '2026-10-02',
                'expected_to' => '2026-10-17',
                'window_status' => 'overdue',
                'internal_rank' => 1,
                'evidence' => nextProcedureEvidence(),
            ],
        ],
    ], $overrides);
}

function nextProcedureTarget(string $kind, User $member): array
{
    if ($kind === 'procedure') {
        $procedureId = nextProcedureProcedureOf($member)->id;

        return [
            '/api/v1/analytics/next-procedure?procedure_id='.$procedureId.'&age_band=25-34',
            NEXT_PROCEDURE_ML_URL.'/api/ml/next-procedure',
            fn (array $overrides = []): array => mlProcedureRulesBody($procedureId, $overrides),
        ];
    }

    $clientId = nextProcedurePatientOf($member)->id;

    return [
        '/api/v1/analytics/next-procedure/clients/'.$clientId,
        NEXT_PROCEDURE_ML_URL.'/api/ml/next-procedure/'.$clientId,
        fn (array $overrides = []): array => mlPatientNextProcedureBody($clientId, $overrides),
    ];
}

dataset('rotas de próximos procedimentos', [
    'por procedimento' => ['procedure'],
    'por paciente' => ['client'],
]);

describe('GET /api/v1/analytics/next-procedure', function (): void {
    it('entrega só os campos do contrato das sequências, repassando lift nulo', function (): void {
        $member = propensityMember('admin');
        $procedureId = nextProcedureProcedureOf($member)->id;
        Http::fake(['ml.test/*' => Http::response(mlProcedureRulesBody($procedureId))]);
        Passport::actingAs($member);

        $this->getJson('/api/v1/analytics/next-procedure?procedure_id='.$procedureId.'&age_band=25-34')
            ->assertOk()
            ->assertExactJson(['data' => [
                'procedure_id' => $procedureId,
                'procedure_name' => 'Limpeza de pele',
                'age_band' => '25-34',
                'feature_date' => '2026-09-27',
                'feature_version' => 'v2',
                'model_version' => 'age-band-sequence-0.1.0',
                'horizon_days' => 180,
                'cohort_size' => 25,
                'low_confidence' => false,
                'rules' => [
                    [
                        'procedure_id' => '01900000-0000-7000-8000-000000000021',
                        'procedure_name' => 'Peeling',
                        'support_count' => 10,
                        'confidence' => 0.4,
                        'lift' => 1.6,
                        'days_p25' => 21.0,
                        'days_median' => 30.0,
                        'days_p75' => 45.5,
                        'evidence' => nextProcedureEvidence(),
                    ],
                    [
                        'procedure_id' => '01900000-0000-7000-8000-000000000022',
                        'procedure_name' => 'Hidratação facial',
                        'support_count' => 5,
                        'confidence' => 0.2,
                        'lift' => null,
                        'days_p25' => 60.0,
                        'days_median' => 90.0,
                        'days_p75' => 120.0,
                        'evidence' => nextProcedureEvidence(),
                    ],
                ],
            ]]);
    });

    it('recusa entrada inválida com 422 sem chamar o ML', function (Closure $query, array $fields): void {
        $member = propensityMember('admin');
        $query = $query($member);
        Http::fake();
        Passport::actingAs($member);

        $response = $this->getJson('/api/v1/analytics/next-procedure'.$query)
            ->assertUnprocessable()
            ->assertJsonPath('code', 'VALIDATION_ERROR');

        expect(array_keys($response->json('details')))->toEqualCanonicalizing($fields);
        Http::assertNothingSent();
    })->with([
        'parâmetros ausentes' => [fn (User $member): string => '', ['procedure_id', 'age_band']],
        'faixa de menor de idade' => [fn (User $member): string => '?procedure_id='.nextProcedureProcedureOf($member)->id.'&age_band=0-17', ['age_band']],
        'faixa que não existe' => [fn (User $member): string => '?procedure_id='.nextProcedureProcedureOf($member)->id.'&age_band=99-100', ['age_band']],
        'procedure_id que não é identificador' => [fn (User $member): string => '?procedure_id=abc&age_band=25-34', ['procedure_id']],
    ]);

    it('responde o mesmo 422 para procedimento de outra clínica e para procedimento inexistente, sem chamar o ML', function (Closure $procedureId): void {
        $member = propensityMember('admin');
        $procedureId = $procedureId();
        Http::fake();
        Passport::actingAs($member);

        $this->getJson('/api/v1/analytics/next-procedure?procedure_id='.$procedureId.'&age_band=25-34')
            ->assertUnprocessable()
            ->assertJsonPath('code', 'VALIDATION_ERROR')
            ->assertJsonPath('details', ['procedure_id' => [NEXT_PROCEDURE_FOREIGN_PROCEDURE_MESSAGE]]);

        Http::assertNothingSent();
    })->with([
        'de outra clínica' => fn (): string => nextProcedureProcedureOf(propensityMember('admin'))->id,
        'inexistente' => fn (): string => (string) Str::uuid(),
    ]);
});

describe('GET /api/v1/analytics/next-procedure/clients/{client}', function (): void {
    it('entrega só os campos do contrato das sugestões da paciente, com window_status, nome do último procedimento nulo e age_band nulo na sugestão da resposta 0.1.0', function (): void {
        $member = propensityMember('admin');
        $patient = nextProcedurePatientOf($member);
        Http::fake(['ml.test/*' => Http::response(mlPatientNextProcedureBody($patient->id))]);
        Passport::actingAs($member);

        $this->getJson('/api/v1/analytics/next-procedure/clients/'.$patient->id)
            ->assertOk()
            ->assertExactJson(['data' => [
                'client_id' => $patient->id,
                'feature_date' => '2026-09-27',
                'feature_version' => 'v2',
                'model_version' => 'age-band-sequence-0.1.0',
                'age_band' => '25-34',
                'missing_age' => false,
                'below_minimum_age' => false,
                'low_confidence' => false,
                'last_procedure' => [
                    'procedure_id' => '01900000-0000-7000-8000-000000000020',
                    'procedure_name' => null,
                    'days_since' => 25,
                ],
                'suggestions' => [
                    [
                        'procedure_id' => '01900000-0000-7000-8000-000000000021',
                        'procedure_name' => 'Peeling',
                        'confidence' => 0.4,
                        'lift' => null,
                        'expected_from' => '2026-09-23',
                        'expected_on' => '2026-10-02',
                        'expected_to' => '2026-10-17',
                        'window_status' => 'overdue',
                        'age_band' => null,
                        'evidence' => nextProcedureEvidence(),
                    ],
                ],
            ]]);
    });

    it('repassa o age_band de cada sugestão, com faixa e nulo lado a lado', function (): void {
        $member = propensityMember('admin');
        $patient = nextProcedurePatientOf($member);
        $suggestion = mlPatientNextProcedureBody($patient->id)['suggestions'][0];
        Http::fake(['ml.test/*' => Http::response(mlPatientNextProcedureBody($patient->id, [
            'model_version' => 'age-band-sequence-0.2.0',
            'suggestions' => [
                array_replace($suggestion, ['age_band' => '25-34']),
                array_replace($suggestion, ['procedure_id' => '01900000-0000-7000-8000-000000000022', 'age_band' => null]),
            ],
        ]))]);
        Passport::actingAs($member);

        $this->getJson('/api/v1/analytics/next-procedure/clients/'.$patient->id)
            ->assertOk()
            ->assertJsonPath('data.suggestions.0.procedure_id', '01900000-0000-7000-8000-000000000021')
            ->assertJsonPath('data.suggestions.0.age_band', '25-34')
            ->assertJsonPath('data.suggestions.1.procedure_id', '01900000-0000-7000-8000-000000000022')
            ->assertJsonPath('data.suggestions.1.age_band', null);
    });

    it('repassa intactos a versão, a probabilidade, o lift nulo e a frase do modelo treinado', function (string $modelVersion): void {
        $member = propensityMember('admin');
        $patient = nextProcedurePatientOf($member);
        $summary = 'Modelo treinado com 18 retornos desta clínica; Peeling costuma vir em cerca de 30 dias.';
        $suggestion = mlPatientNextProcedureBody($patient->id)['suggestions'][0];
        Http::fake(['ml.test/*' => Http::response(mlPatientNextProcedureBody($patient->id, [
            'feature_version' => 'v3',
            'model_version' => $modelVersion,
            'suggestions' => [
                array_replace($suggestion, [
                    'confidence' => 0.6731,
                    'lift' => null,
                    'evidence' => array_replace(nextProcedureEvidence(), ['summary' => $summary]),
                ]),
            ],
        ]))]);
        Passport::actingAs($member);

        $this->getJson('/api/v1/analytics/next-procedure/clients/'.$patient->id)
            ->assertOk()
            ->assertJsonPath('data.feature_version', 'v3')
            ->assertJsonPath('data.model_version', $modelVersion)
            ->assertJsonPath('data.suggestions.0.confidence', 0.6731)
            ->assertJsonPath('data.suggestions.0.lift', null)
            ->assertJsonPath('data.suggestions.0.evidence.summary', $summary);
    })->with([
        'treinado em uma clínica' => ['trained-next-procedure-0.4.0+3f9a1c7e'],
        'retreinado com outro artefato' => ['trained-next-procedure-0.4.0+0b4d92aa'],
    ]);

    it('continua aceitando as versões do modelo de regras', function (string $modelVersion): void {
        $member = propensityMember('admin');
        $patient = nextProcedurePatientOf($member);
        Http::fake(['ml.test/*' => Http::response(mlPatientNextProcedureBody($patient->id, [
            'model_version' => $modelVersion,
        ]))]);
        Passport::actingAs($member);

        $this->getJson('/api/v1/analytics/next-procedure/clients/'.$patient->id)
            ->assertOk()
            ->assertJsonPath('data.model_version', $modelVersion);
    })->with([
        'age-band-sequence-0.3.0',
        'age-band-sequence-0.2.0',
        'age-band-sequence-0.1.0',
    ]);

    it('responde NOT_FOUND sem chamar o ML quando o id não é paciente da clínica', function (Closure $target): void {
        $member = propensityMember('admin');
        $clientId = $target($member);
        Http::fake();
        Passport::actingAs($member);

        $this->getJson('/api/v1/analytics/next-procedure/clients/'.$clientId)
            ->assertNotFound()
            ->assertJsonPath('code', 'NOT_FOUND');

        Http::assertNothingSent();
    })->with([
        'paciente de outra clínica' => fn (User $member): string => nextProcedurePatientOf(propensityMember('admin'))->id,
        'id inexistente' => fn (User $member): string => (string) Str::uuid(),
        'funcionário da mesma clínica' => fn (User $member): string => nextProcedurePatientOf($member, 'receptionist')->id,
    ]);
});

describe('próximos procedimentos, nas duas rotas', function (): void {
    it('repassa os nulos do ML sem recalcular', function (string $kind, array $overrides, array $expected): void {
        $member = propensityMember('admin');
        [$route, , $body] = nextProcedureTarget($kind, $member);
        Http::fake(['ml.test/*' => Http::response($body($overrides))]);
        Passport::actingAs($member);

        $response = $this->getJson($route)->assertOk();

        foreach ($expected as $path => $value) {
            $response->assertJsonPath($path, $value);
        }
    })->with([
        'faixa sem sequência e coorte abaixo do piso' => [
            'procedure',
            ['age_band' => null, 'cohort_size' => null, 'low_confidence' => true],
            ['data.age_band' => null, 'data.cohort_size' => null, 'data.low_confidence' => true],
        ],
        'paciente sem histórico' => [
            'client',
            ['last_procedure' => null, 'suggestions' => []],
            ['data.last_procedure' => null, 'data.suggestions' => []],
        ],
        'paciente sem faixa servida, com sugestão do geral da clínica' => [
            'client',
            ['age_band' => null, 'suggestions' => [
                array_replace(mlPatientNextProcedureBody('')['suggestions'][0], ['age_band' => null]),
            ]],
            ['data.age_band' => null, 'data.suggestions.0.procedure_id' => '01900000-0000-7000-8000-000000000021', 'data.suggestions.0.age_band' => null],
        ],
    ]);

    it('chama o ML com o token e a clínica do usuário autenticado, ignorando o X-Tenant-Id enviado', function (string $kind): void {
        $member = propensityMember('owner');
        [$route, $mlUrl, $body] = nextProcedureTarget($kind, $member);
        $otherClinic = Clinic::factory()->create();
        Http::fake(['ml.test/*' => Http::response($body())]);
        Passport::actingAs($member);

        $this->getJson($route, ['X-Tenant-Id' => $otherClinic->id])->assertOk();

        parse_str((string) parse_url($route, PHP_URL_QUERY), $expectedQuery);

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'GET'
            && Str::before($request->url(), '?') === $mlUrl
            && $request->data() === $expectedQuery
            && $request->header('Authorization') === ['Bearer '.NEXT_PROCEDURE_ML_TOKEN]
            && $request->header('X-Tenant-Id') === [$member->clinic_id]);
    })->with('rotas de próximos procedimentos');

    it('recusa com 403 FORBIDDEN a recepcionista, sem analytics.view, sem chamar o ML', function (string $kind): void {
        $member = propensityMember('receptionist');
        [$route] = nextProcedureTarget($kind, $member);
        Http::fake();
        Passport::actingAs($member);

        $this->getJson($route)
            ->assertForbidden()
            ->assertJsonPath('code', 'FORBIDDEN');

        Http::assertNothingSent();
    })->with('rotas de próximos procedimentos');

    it('traduz o 404 do ML para NOT_FOUND', function (string $kind): void {
        $member = propensityMember('admin');
        [$route] = nextProcedureTarget($kind, $member);
        Http::fake(['ml.test/*' => Http::response(['detail' => NEXT_PROCEDURE_ML_TOKEN], 404)]);
        Passport::actingAs($member);

        $this->getJson($route)
            ->assertNotFound()
            ->assertExactJson(['error' => true, 'code' => 'NOT_FOUND', 'message' => 'Recurso não encontrado.']);
    })->with('rotas de próximos procedimentos');

    it('responde SERVICE_UNAVAILABLE quando o ML falha ou responde fora do contrato', function (string $kind, Closure $stub): void {
        $member = propensityMember('admin');
        [$route, , $body] = nextProcedureTarget($kind, $member);
        Http::fake(['ml.test/*' => fn () => $stub($body)]);
        Passport::actingAs($member);

        $response = $this->getJson($route)
            ->assertStatus(503)
            ->assertExactJson([
                'error' => true,
                'code' => 'SERVICE_UNAVAILABLE',
                'message' => 'O serviço de recomendação está indisponível. Tente novamente em instantes.',
            ]);

        expect($response->getContent())->not->toContain(NEXT_PROCEDURE_ML_TOKEN);
    })->with([
        'procedimento: ML responde 400' => ['procedure', fn (Closure $body) => Http::response(['detail' => NEXT_PROCEDURE_ML_TOKEN], 400)],
        'procedimento: ML responde 401' => ['procedure', fn (Closure $body) => Http::response(['detail' => 'token inválido'], 401)],
        'procedimento: ML responde 502' => ['procedure', fn (Closure $body) => Http::response(['detail' => 'feature store'], 502)],
        'procedimento: ML responde 503' => ['procedure', fn (Closure $body) => Http::response(['detail' => 'sem token'], 503)],
        'procedimento: ML responde 504' => ['procedure', fn (Closure $body) => Http::response(['detail' => 'timeout'], 504)],
        'procedimento: conexão expira' => ['procedure', fn (Closure $body) => throw new ConnectionException('cURL error 28: timed out')],
        'procedimento: procedure_id diferente do pedido' => ['procedure', fn (Closure $body) => Http::response($body(['procedure_id' => (string) Str::uuid()]))],
        'procedimento: faixa diferente da pedida' => ['procedure', fn (Closure $body) => Http::response($body(['age_band' => '35-44']))],
        'procedimento: cohort_size como string' => ['procedure', fn (Closure $body) => Http::response($body(['cohort_size' => '25']))],
        'procedimento: rules ausente' => ['procedure', fn (Closure $body) => Http::response(array_diff_key($body(), ['rules' => true]))],
        'procedimento: confidence acima de 1' => ['procedure', fn (Closure $body) => Http::response($body(['rules' => [
            array_replace($body()['rules'][0], ['confidence' => 1.5]),
        ]]))],
        'paciente: ML responde 502' => ['client', fn (Closure $body) => Http::response(['detail' => 'feature store'], 502)],
        'paciente: conexão expira' => ['client', fn (Closure $body) => throw new ConnectionException('cURL error 28: timed out')],
        'paciente: client_id de outra paciente' => ['client', fn (Closure $body) => Http::response($body(['client_id' => (string) Str::uuid()]))],
        'paciente: window_status desconhecido' => ['client', fn (Closure $body) => Http::response($body(['suggestions' => [
            array_replace($body()['suggestions'][0], ['window_status' => 'soon']),
        ]]))],
        'paciente: last_procedure sem days_since' => ['client', fn (Closure $body) => Http::response($body(['last_procedure' => [
            'procedure_id' => '01900000-0000-7000-8000-000000000020',
            'procedure_name' => 'Limpeza de pele',
        ]]))],
        'paciente: missing_age como inteiro' => ['client', fn (Closure $body) => Http::response($body(['missing_age' => 0]))],
        'paciente: age_band de sugestão de menor de idade' => ['client', fn (Closure $body) => Http::response($body(['suggestions' => [
            array_replace($body()['suggestions'][0], ['age_band' => '0-17']),
        ]]))],
        'paciente: age_band de sugestão que não existe' => ['client', fn (Closure $body) => Http::response($body(['suggestions' => [
            array_replace($body()['suggestions'][0], ['age_band' => '99-100']),
        ]]))],
        'paciente: age_band de sugestão como inteiro' => ['client', fn (Closure $body) => Http::response($body(['suggestions' => [
            array_replace($body()['suggestions'][0], ['age_band' => 25]),
        ]]))],
        'paciente: age_band de sugestão válido mas diferente da faixa servida' => ['client', fn (Closure $body) => Http::response($body(['age_band' => '25-34', 'suggestions' => [
            array_replace($body()['suggestions'][0], ['age_band' => '35-44']),
        ]]))],
        'paciente: age_band de sugestão com a faixa servida nula' => ['client', fn (Closure $body) => Http::response($body(['age_band' => null, 'suggestions' => [
            array_replace($body()['suggestions'][0], ['age_band' => '25-34']),
        ]]))],
    ]);
});
