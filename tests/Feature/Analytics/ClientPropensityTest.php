<?php

declare(strict_types=1);

use App\Models\Clinic;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

const CLIENT_PROPENSITY_ML_URL = 'http://ml.test';
const CLIENT_PROPENSITY_ML_TOKEN = 'segredo-do-ml-por-paciente';

beforeEach(function (): void {
    config([
        'services.ml_service.url' => CLIENT_PROPENSITY_ML_URL,
        'services.ml_service.token' => CLIENT_PROPENSITY_ML_TOKEN,
    ]);
});

function clientPropensityRoute(string $clientId): string
{
    return '/api/v1/analytics/procedure-propensity/clients/'.$clientId;
}

function patientOf(User $member, string $role = 'client'): User
{
    app(PermissionRegistrar::class)->setPermissionsTeamId($member->clinic_id);

    $patient = User::factory()->create(['clinic_id' => $member->clinic_id, 'is_active' => true]);
    $patient->assignRole($role);

    return $patient;
}

function mlClientBody(string $clientId, array $overrides = []): array
{
    return array_replace([
        'client_id' => $clientId,
        'clinic_id' => 'clinica-que-o-ml-devolveu',
        'feature_date' => '2026-09-27',
        'feature_version' => 'v2',
        'model_version' => 'age-band-popularity-0.1.0',
        'age_band' => '25-34',
        'missing_age' => false,
        'below_minimum_age' => false,
        'low_confidence' => false,
        'birth_date' => '1995-04-12',
        'debug' => ['token' => CLIENT_PROPENSITY_ML_TOKEN],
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

describe('GET /api/v1/analytics/procedure-propensity/clients/{client}', function (): void {
    it('entrega a admin e owner só os campos declarados da recomendação do paciente', function (string $role): void {
        $member = propensityMember($role);
        $patient = patientOf($member);
        Http::fake(['ml.test/*' => Http::response(mlClientBody($patient->id))]);
        Passport::actingAs($member);

        $this->getJson(clientPropensityRoute($patient->id))
            ->assertOk()
            ->assertExactJson(['data' => [
                'client_id' => $patient->id,
                'feature_date' => '2026-09-27',
                'feature_version' => 'v2',
                'model_version' => 'age-band-popularity-0.1.0',
                'age_band' => '25-34',
                'missing_age' => false,
                'below_minimum_age' => false,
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

    it('responde 200 com age_band nula quando o paciente não tem idade conhecida', function (): void {
        $member = propensityMember('admin');
        $patient = patientOf($member);
        Http::fake(['ml.test/*' => Http::response(mlClientBody($patient->id, [
            'age_band' => null,
            'missing_age' => true,
            'low_confidence' => true,
            'recommendations' => [],
        ]))]);
        Passport::actingAs($member);

        $this->getJson(clientPropensityRoute($patient->id))
            ->assertOk()
            ->assertJsonPath('data.age_band', null)
            ->assertJsonPath('data.missing_age', true)
            ->assertJsonPath('data.recommendations', []);
    });

    it('repassa a faixa 65+ do paciente como label', function (): void {
        $member = propensityMember('admin');
        $patient = patientOf($member);
        Http::fake(['ml.test/*' => Http::response(mlClientBody($patient->id, ['age_band' => '65+']))]);
        Passport::actingAs($member);

        $this->getJson(clientPropensityRoute($patient->id))
            ->assertOk()
            ->assertJsonPath('data.age_band', '65+');
    });

    it('recusa quem não é admin nem owner sem chamar o ML', function (string $role): void {
        $member = propensityMember($role);
        $patient = patientOf($member);
        Http::fake();
        Passport::actingAs($member);

        $this->getJson(clientPropensityRoute($patient->id))->assertForbidden();

        Http::assertNothingSent();
    })->with(['professional', 'receptionist', 'client']);

    it('exige autenticação sem chamar o ML', function (): void {
        $patient = patientOf(propensityMember('admin'));
        Http::fake();

        $this->getJson(clientPropensityRoute($patient->id))->assertUnauthorized();

        Http::assertNothingSent();
    });

    it('responde NOT_FOUND sem chamar o ML quando o id não é paciente da clínica', function (Closure $target): void {
        $member = propensityMember('admin');
        $clientId = $target($member);
        Http::fake();
        Passport::actingAs($member);

        $this->getJson(clientPropensityRoute($clientId))
            ->assertNotFound()
            ->assertJsonPath('code', 'NOT_FOUND');

        Http::assertNothingSent();
    })->with([
        'paciente de outra clínica' => fn (User $member): string => patientOf(propensityMember('admin'))->id,
        'funcionário da mesma clínica' => fn (User $member): string => patientOf($member, 'receptionist')->id,
        'id inexistente' => fn (User $member): string => (string) Str::uuid(),
    ]);

    it('chama o ML pelo id do paciente com o token e a clínica do usuário, ignorando o X-Tenant-Id enviado', function (): void {
        $member = propensityMember('owner');
        $patient = patientOf($member);
        $otherClinic = Clinic::factory()->create();
        Http::fake(['ml.test/*' => Http::response(mlClientBody($patient->id))]);
        Passport::actingAs($member);

        $this->getJson(clientPropensityRoute($patient->id), ['X-Tenant-Id' => $otherClinic->id])->assertOk();

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'GET'
            && $request->url() === CLIENT_PROPENSITY_ML_URL.'/api/ml/procedure-propensity/'.$patient->id
            && $request->header('Authorization') === ['Bearer '.CLIENT_PROPENSITY_ML_TOKEN]
            && $request->header('X-Tenant-Id') === [$member->clinic_id]);
    });

    it('traduz o 404 do ML para NOT_FOUND', function (): void {
        $member = propensityMember('admin');
        $patient = patientOf($member);
        Http::fake(['ml.test/*' => Http::response(['detail' => CLIENT_PROPENSITY_ML_TOKEN], 404)]);
        Passport::actingAs($member);

        $this->getJson(clientPropensityRoute($patient->id))
            ->assertNotFound()
            ->assertExactJson(['error' => true, 'code' => 'NOT_FOUND', 'message' => 'Recurso não encontrado.']);
    });

    it('responde SERVICE_UNAVAILABLE sem repassar o corpo do ML nem vazar o token', function (Closure $stub): void {
        $member = propensityMember('admin');
        $patient = patientOf($member);
        Http::fake(['ml.test/*' => fn () => $stub($patient->id)]);
        $logged = captureLogLines();
        Passport::actingAs($member);

        $response = $this->getJson(clientPropensityRoute($patient->id))
            ->assertStatus(503)
            ->assertExactJson([
                'error' => true,
                'code' => 'SERVICE_UNAVAILABLE',
                'message' => 'O serviço de recomendação está indisponível. Tente novamente em instantes.',
            ]);

        expect($response->getContent())->not->toContain(CLIENT_PROPENSITY_ML_TOKEN)
            ->and($logged())->not->toContain(CLIENT_PROPENSITY_ML_TOKEN);
    })->with([
        'ML responde 400' => fn (string $id) => Http::response(['detail' => CLIENT_PROPENSITY_ML_TOKEN], 400),
        'ML responde 401' => fn (string $id) => Http::response(['detail' => CLIENT_PROPENSITY_ML_TOKEN], 401),
        'ML responde 503' => fn (string $id) => Http::response(['detail' => CLIENT_PROPENSITY_ML_TOKEN], 503),
        'conexão falha' => fn (string $id) => throw new ConnectionException('cURL error 28: timed out'),
        'corpo não é JSON' => fn (string $id) => Http::response('<html>'.CLIENT_PROPENSITY_ML_TOKEN.'</html>', 200),
        'client_id de outro paciente' => fn (string $id) => Http::response(mlClientBody((string) Str::uuid())),
        'client_id ausente' => fn (string $id) => Http::response(array_diff_key(mlClientBody($id), ['client_id' => true])),
        'missing_age como string' => fn (string $id) => Http::response(mlClientBody($id, ['missing_age' => '1'])),
        'below_minimum_age ausente' => fn (string $id) => Http::response(array_diff_key(mlClientBody($id), ['below_minimum_age' => true])),
        'age_band 0-17, que não recebe recomendação' => fn (string $id) => Http::response(mlClientBody($id, ['age_band' => '0-17'])),
        'age_band 35+, que não é faixa do domínio' => fn (string $id) => Http::response(mlClientBody($id, ['age_band' => '35+'])),
        'age_band banana' => fn (string $id) => Http::response(mlClientBody($id, ['age_band' => 'banana'])),
        'age_band vazia' => fn (string $id) => Http::response(mlClientBody($id, ['age_band' => ''])),
    ]);

    it('registra no log a rota da falha como template, sem o id do paciente nem o token', function (Closure $stub): void {
        $member = propensityMember('admin');
        $patient = patientOf($member);
        Http::fake(['ml.test/*' => fn () => $stub($patient->id)]);
        $logged = captureLogLines();
        Passport::actingAs($member);

        $this->getJson(clientPropensityRoute($patient->id))->assertStatus(503);

        expect($logged())->toContain('/api/ml/procedure-propensity/{client_id}')
            ->not->toContain($patient->id)
            ->not->toContain(CLIENT_PROPENSITY_ML_TOKEN);
    })->with([
        'ML responde 500' => fn (string $id) => Http::response(['detail' => $id], 500),
        // O Guzzle real põe a URL completa, com o id do paciente, na mensagem da ConnectionException.
        'conexão falha' => fn (string $id) => throw new ConnectionException(
            'cURL error 28: timed out for '.CLIENT_PROPENSITY_ML_URL.'/api/ml/procedure-propensity/'.$id
        ),
        'corpo fora do contrato' => fn (string $id) => Http::response(mlClientBody($id, ['missing_age' => 1])),
    ]);
});
