<?php

declare(strict_types=1);

use App\Enums\AppointmentStatus;
use App\Enums\ClientAlertType;
use App\Enums\ClinicalRecordStatus;
use App\Models\Appointment;
use App\Models\ClientAlert;
use App\Models\ClientNote;
use App\Models\Clinic;
use App\Models\ClinicalRecord;
use App\Models\ClinicalRecordAddendum;
use App\Models\Procedure;
use App\Models\User;
use App\Repositories\Contracts\MedicalRecordAuditRepositoryInterface;
use App\Services\Pdf\Contracts\PdfRendererInterface;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Str;
use Laravel\Passport\Passport;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\FakePdfRenderer;

uses(RefreshDatabase::class);

const MR_EXPORT_PER_MINUTE = 5;

const MR_EXPORT_PER_HOUR = 30;

function mrExportMember(string $clinicId, string $role, array $attributes = []): User
{
    app(PermissionRegistrar::class)->setPermissionsTeamId($clinicId);

    $user = User::factory()->create([...$attributes, 'clinic_id' => $clinicId, 'is_active' => true]);
    $user->assignRole($role);

    return $user;
}

function mrExportAppointment(User $client, User $professional, AppointmentStatus $status, string $startsAtUtc, float $price = 0.0, ?Procedure $procedure = null): Appointment
{
    $start = CarbonImmutable::parse($startsAtUtc, 'UTC');

    return Appointment::factory()->create([
        'clinic_id' => $client->clinic_id,
        'client_id' => $client->id,
        'professional_id' => $professional->id,
        'procedure_id' => ($procedure ?? Procedure::factory()->create(['clinic_id' => $client->clinic_id]))->id,
        'starts_at' => $start,
        'ends_at' => $start->addHour(),
        'status' => $status,
        'price' => $price,
    ]);
}

function mrExportRecord(Appointment $appointment, array $attributes = []): ClinicalRecord
{
    return ClinicalRecord::factory()->create([
        'clinic_id' => $appointment->clinic_id,
        'appointment_id' => $appointment->id,
        'client_id' => $appointment->client_id,
        'professional_id' => $appointment->professional_id,
        ...$attributes,
    ]);
}

function mrExportUrl(User $client): string
{
    return "/api/v1/clients/{$client->id}/medical-record.pdf";
}

function mrExportAuditEntries(): Collection
{
    return Activity::query()->where('log_name', 'medical-records')->orderBy('id')->get();
}

function mrExportViewData(array $overrides = []): array
{
    return array_replace_recursive([
        'clinic' => ['name' => 'Clínica Aurora'],
        'issued_at' => '14/01/2030 23:30',
        'patient' => [
            'name' => 'Maria Conceição',
            'age' => 39,
            'birth_date' => null,
            'gender' => 'Feminino',
            'phone' => null,
            'email' => null,
            'cpf' => '***.982.247-**',
            'is_vip' => false,
        ],
        'summary' => [
            'completed_sessions' => 0,
            'first_visit' => null,
            'last_visit' => null,
            'next_appointment' => null,
            'total_investment' => 'R$ 0,00',
        ],
        'alerts' => [],
        'sessions' => [],
        'notes' => [],
    ], $overrides);
}

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2030-01-15 02:30:00', 'UTC'));

    $this->renderer = new FakePdfRenderer;
    $this->app->instance(PdfRendererInterface::class, $this->renderer);

    $this->clinic = Clinic::factory()->create(['name' => 'Clínica Aurora', 'timezone' => 'America/Sao_Paulo']);
    $this->otherClinic = Clinic::factory()->create(['timezone' => 'America/Sao_Paulo']);

    $this->owner = mrExportMember($this->clinic->id, 'owner');
    $this->admin = mrExportMember($this->clinic->id, 'admin', ['name' => 'Ana Gestora']);
    $this->professional = mrExportMember($this->clinic->id, 'professional', ['name' => 'Bruno Esteticista']);
    $this->colleague = mrExportMember($this->clinic->id, 'professional', ['name' => 'Carla Fisioterapeuta']);
    $this->receptionist = mrExportMember($this->clinic->id, 'receptionist');

    $this->patient = mrExportMember($this->clinic->id, 'client', [
        'name' => 'Maria Souza',
        'cpf' => '52998224725',
        'birth_date' => '1990-05-20',
        'gender' => 'female',
        'phone' => '(48) 99999-0000',
        'email' => 'maria@example.com',
        'is_vip' => true,
    ]);

    $this->otherPatient = mrExportMember($this->clinic->id, 'client');
    $this->foreignPatient = mrExportMember($this->otherClinic->id, 'client');
    $this->foreignProfessional = mrExportMember($this->otherClinic->id, 'professional');

    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);

    $this->limpeza = Procedure::factory()->create(['clinic_id' => $this->clinic->id, 'name' => 'Limpeza de Pele']);
    $this->peeling = Procedure::factory()->create(['clinic_id' => $this->clinic->id, 'name' => 'Peeling Químico']);

    $this->oldest = mrExportAppointment($this->patient, $this->professional, AppointmentStatus::Completed, '2029-11-03 12:00:00', 1000.0, $this->limpeza);
    $this->latest = mrExportAppointment($this->patient, $this->professional, AppointmentStatus::Completed, '2030-01-10 01:00:00', 200.0, $this->peeling);
    mrExportAppointment($this->patient, $this->professional, AppointmentStatus::Completed, '2029-12-01 12:00:00', 34.56);
    mrExportAppointment($this->patient, $this->professional, AppointmentStatus::Pending, '2030-01-20 13:00:00', 500.0);
});

describe('GET /api/v1/clients/{client}/medical-record.pdf — download', function (): void {
    it('entrega o PDF como anexo nomeado pela data de emissão no fuso da clínica, sem o nome do paciente', function (): void {
        Passport::actingAs($this->admin);

        $response = $this->get(mrExportUrl($this->patient))->assertOk();

        expect($response->headers->get('Content-Type'))->toBe('application/pdf')
            ->and($response->headers->get('Content-Disposition'))->toBe('attachment; filename=prontuario-2030-01-14.pdf')
            ->and($response->getContent())->toBe(FakePdfRenderer::CONTENTS)
            ->and($this->renderer->renders())->toHaveCount(1)
            ->and($this->renderer->renders()[0]['view'])->toBe('pdf.medical-record');
    });
});

describe('GET /api/v1/clients/{client}/medical-record.pdf — conteúdo', function (): void {
    it('identifica a clínica, a emissão no fuso local e o paciente com VIP, CPF completo e nascimento para quem vê a identidade inteira', function (string $actor): void {
        Passport::actingAs($this->{$actor});

        $this->get(mrExportUrl($this->patient))->assertOk();

        $data = $this->renderer->lastData();

        expect($data['clinic']['name'])->toBe('Clínica Aurora')
            ->and($data['issued_at'])->toBe('14/01/2030 23:30')
            ->and($data['patient'])->toBe([
                'name' => 'Maria Souza',
                'age' => 39,
                'birth_date' => '20/05/1990',
                'gender' => 'Feminino',
                'phone' => '(48) 99999-0000',
                'email' => 'maria@example.com',
                'cpf' => '529.982.247-25',
                'is_vip' => true,
            ]);
    })->with(['admin', 'owner']);

    it('mostra ao profissional que atendeu o CPF parcial e a idade, sem a data de nascimento', function (): void {
        Passport::actingAs($this->professional);

        $this->get(mrExportUrl($this->patient))->assertOk();

        expect($this->renderer->lastData()['patient'])
            ->cpf->toBe('***.982.247-**')
            ->birth_date->toBeNull()
            ->age->toBe(39);
    });

    it('traz o mesmo agregado do resumo do paciente, com datas no fuso da clínica e investimento em reais com milhar', function (): void {
        Passport::actingAs($this->admin);

        $summary = $this->getJson("/api/v1/clients/{$this->patient->id}/summary")->assertOk()->json('data');
        $this->get(mrExportUrl($this->patient))->assertOk();

        $local = fn (string $iso, string $format): string => CarbonImmutable::parse($iso)->setTimezone('America/Sao_Paulo')->format($format);

        expect($this->renderer->lastData()['summary'])->toBe([
            'completed_sessions' => $summary['completed_sessions'],
            'first_visit' => $local($summary['first_visit'], 'd/m/Y'),
            'last_visit' => $local($summary['last_visit'], 'd/m/Y'),
            'next_appointment' => $local($summary['next_appointment'], 'd/m/Y H:i'),
            'total_investment' => 'R$ 1.234,56',
        ])->and($this->renderer->lastData()['summary'])->toBe([
            'completed_sessions' => 3,
            'first_visit' => '03/11/2029',
            'last_visit' => '09/01/2030',
            'next_appointment' => '20/01/2030 10:00',
            'total_investment' => 'R$ 1.234,56',
        ]);
    });

    it('lista só as sessões com prontuário, da mais recente para a mais antiga, com selo, nota, pele, produtos e adendos em ordem', function (): void {
        $finalized = mrExportRecord($this->oldest, [
            'status' => ClinicalRecordStatus::Finalized,
            'finalized_at' => '2029-11-03 13:30:00',
            'notes' => 'Pele reagiu bem.',
            'skin_observations' => ['oleosa', 'poros dilatados'],
            'applied_products' => ['Ácido glicólico', 'Protetor FPS 50'],
        ]);
        mrExportRecord($this->latest, [
            'status' => ClinicalRecordStatus::Draft,
            'notes' => 'Retorno em 15 dias.',
            'skin_observations' => [],
            'applied_products' => [],
        ]);

        ClinicalRecordAddendum::factory()->create([
            'clinic_id' => $this->clinic->id,
            'clinical_record_id' => $finalized->id,
            'author_id' => $this->professional->id,
            'notes' => 'Segundo adendo.',
            'created_at' => '2029-11-05 12:00:00',
        ]);
        ClinicalRecordAddendum::factory()->create([
            'clinic_id' => $this->clinic->id,
            'clinical_record_id' => $finalized->id,
            'author_id' => $this->colleague->id,
            'notes' => 'Primeiro adendo.',
            'created_at' => '2029-11-04 01:30:00',
        ]);

        Passport::actingAs($this->admin);

        $this->get(mrExportUrl($this->patient))->assertOk();

        expect($this->renderer->lastData()['sessions'])->toBe([
            [
                'date' => '09/01/2030 22:00',
                'procedure' => 'Peeling Químico',
                'professional' => 'Bruno Esteticista',
                'finalized' => false,
                'status' => 'Em aberto',
                'notes' => 'Retorno em 15 dias.',
                'skin_observations' => [],
                'applied_products' => [],
                'addenda' => [],
            ],
            [
                'date' => '03/11/2029 09:00',
                'procedure' => 'Limpeza de Pele',
                'professional' => 'Bruno Esteticista',
                'finalized' => true,
                'status' => 'Finalizado',
                'notes' => 'Pele reagiu bem.',
                'skin_observations' => ['oleosa', 'poros dilatados'],
                'applied_products' => ['Ácido glicólico', 'Protetor FPS 50'],
                'addenda' => [
                    ['author' => 'Carla Fisioterapeuta', 'date' => '03/11/2029 22:30', 'notes' => 'Primeiro adendo.'],
                    ['author' => 'Bruno Esteticista', 'date' => '05/11/2029 09:00', 'notes' => 'Segundo adendo.'],
                ],
            ],
        ]);
    });

    it('traz os alertas com a alergia primeiro e as anotações com autor, data local e texto', function (): void {
        ClientAlert::factory()->create([
            'clinic_id' => $this->clinic->id,
            'client_id' => $this->patient->id,
            'type' => ClientAlertType::Caution,
            'description' => 'Hipertensa.',
            'created_at' => '2029-10-01 12:00:00',
        ]);
        ClientAlert::factory()->allergy()->create([
            'clinic_id' => $this->clinic->id,
            'client_id' => $this->patient->id,
            'description' => 'Dipirona.',
            'created_at' => '2029-12-01 12:00:00',
        ]);
        ClientNote::factory()->create([
            'clinic_id' => $this->clinic->id,
            'client_id' => $this->patient->id,
            'author_id' => $this->admin->id,
            'content' => 'Prefere horários pela manhã.',
            'created_at' => '2030-01-12 01:00:00',
        ]);

        Passport::actingAs($this->admin);

        $this->get(mrExportUrl($this->patient))->assertOk();

        expect($this->renderer->lastData()['alerts'])->toBe([
            ['type' => 'Alergia', 'description' => 'Dipirona.'],
            ['type' => 'Atenção', 'description' => 'Hipertensa.'],
        ])->and($this->renderer->lastData()['notes'])->toBe([
            ['author' => 'Ana Gestora', 'date' => '11/01/2030 22:00', 'content' => 'Prefere horários pela manhã.'],
        ]);
    });

    it('deixa de fora prontuário, alerta e anotação de outro paciente e de outra clínica', function (): void {
        mrExportRecord(mrExportAppointment($this->otherPatient, $this->professional, AppointmentStatus::Completed, '2030-01-02 12:00:00'));
        ClientAlert::factory()->allergy()->create(['clinic_id' => $this->clinic->id, 'client_id' => $this->otherPatient->id]);
        ClientNote::factory()->create(['clinic_id' => $this->clinic->id, 'client_id' => $this->otherPatient->id, 'author_id' => $this->admin->id]);

        $foreignAppointment = Appointment::factory()->create([
            'clinic_id' => $this->otherClinic->id,
            'client_id' => $this->patient->id,
            'professional_id' => $this->foreignProfessional->id,
            'procedure_id' => Procedure::factory()->create(['clinic_id' => $this->otherClinic->id])->id,
            'starts_at' => '2030-01-03 12:00:00',
            'ends_at' => '2030-01-03 13:00:00',
            'status' => AppointmentStatus::Completed,
        ]);
        mrExportRecord($foreignAppointment);
        ClientAlert::factory()->allergy()->create(['clinic_id' => $this->otherClinic->id, 'client_id' => $this->patient->id]);
        ClientNote::factory()->create(['clinic_id' => $this->otherClinic->id, 'client_id' => $this->patient->id, 'author_id' => $this->foreignProfessional->id]);

        Passport::actingAs($this->admin);

        $this->get(mrExportUrl($this->patient))->assertOk();

        expect($this->renderer->lastData())
            ->sessions->toBe([])
            ->alerts->toBe([])
            ->notes->toBe([])
            ->summary->toBe([
                'completed_sessions' => 3,
                'first_visit' => '03/11/2029',
                'last_visit' => '09/01/2030',
                'next_appointment' => '20/01/2030 10:00',
                'total_investment' => 'R$ 1.234,56',
            ]);
    });

    it('traduz o sexo do paciente para o rótulo em português e deixa vazio quando não informado', function (?string $gender, ?string $label): void {
        $patient = mrExportMember($this->clinic->id, 'client', ['gender' => $gender]);

        Passport::actingAs($this->admin);

        $this->get(mrExportUrl($patient))->assertOk();

        expect($this->renderer->lastData()['patient']['gender'])->toBe($label);
    })->with([
        'masculino' => ['male', 'Masculino'],
        'outro' => ['other', 'Outro'],
        'não informado' => [null, null],
    ]);

    it('exporta paciente sem atendimento, alerta, prontuário nem anotação com as seções vazias', function (): void {
        $blank = mrExportMember($this->clinic->id, 'client', ['birth_date' => null, 'cpf' => null, 'gender' => null, 'is_vip' => false]);

        Passport::actingAs($this->admin);

        $this->get(mrExportUrl($blank))->assertOk();

        expect($this->renderer->lastData())
            ->summary->toBe([
                'completed_sessions' => 0,
                'first_visit' => null,
                'last_visit' => null,
                'next_appointment' => null,
                'total_investment' => 'R$ 0,00',
            ])
            ->sessions->toBe([])
            ->alerts->toBe([])
            ->notes->toBe([])
            ->and($this->renderer->lastData()['patient'])
            ->is_vip->toBeFalse()
            ->age->toBeNull()
            ->cpf->toBeNull();
    });
});

describe('GET /api/v1/clients/{client}/medical-record.pdf — autorização', function (): void {
    it('exige autenticação', function (): void {
        $this->getJson(mrExportUrl($this->patient))
            ->assertUnauthorized()
            ->assertJsonPath('code', 'UNAUTHENTICATED');
    });

    it('recusa papel sem acesso ao prontuário', function (string $actor): void {
        Passport::actingAs($actor === 'patient' ? $this->patient : $this->{$actor});

        $this->getJson(mrExportUrl($this->patient))
            ->assertForbidden()
            ->assertJsonPath('code', 'FORBIDDEN');

        expect($this->renderer->renders())->toBe([]);
    })->with(['receptionist', 'patient']);

    it('responde não encontrado sem gerar PDF', function (Closure $scenario): void {
        [$actor, $target] = $scenario->call($this);

        Passport::actingAs($actor);

        $this->getJson("/api/v1/clients/{$target}/medical-record.pdf")
            ->assertNotFound()
            ->assertJsonPath('code', 'NOT_FOUND');

        expect($this->renderer->renders())->toBe([]);
    })->with([
        'profissional que não atendeu o paciente' => [fn (): array => [$this->colleague, $this->patient->id]],
        'paciente de outra clínica' => [fn (): array => [$this->admin, $this->foreignPatient->id]],
        'alvo que não é cliente' => [fn (): array => [$this->admin, $this->colleague->id]],
        'id inexistente' => [fn (): array => [$this->admin, (string) Str::uuid()]],
    ]);
});

describe('GET /api/v1/clients/{client}/medical-record.pdf — limite de downloads', function (): void {
    it('recusa o sexto download do mesmo usuário no minuto com 429, envelope padronizado e Retry-After, sem gerar PDF nem registro de auditoria', function (): void {
        Passport::actingAs($this->admin);

        foreach (range(1, MR_EXPORT_PER_MINUTE) as $_) {
            $this->get(mrExportUrl($this->patient))->assertOk();
        }

        $response = $this->getJson(mrExportUrl($this->patient))->assertStatus(429);

        expect($response->json())->toBe([
            'error' => true,
            'code' => 'TOO_MANY_REQUESTS',
            'message' => 'Muitas tentativas. Aguarde alguns instantes e tente de novo.',
        ])
            ->and((int) $response->headers->get('Retry-After'))->toBeGreaterThan(0)->toBeLessThanOrEqual(60)
            ->and($this->renderer->renders())->toHaveCount(MR_EXPORT_PER_MINUTE)
            ->and(mrExportAuditEntries())->toHaveCount(MR_EXPORT_PER_MINUTE);
    });

    it('não gasta a cota de downloads de um usuário com os downloads de outro', function (): void {
        Passport::actingAs($this->admin);

        foreach (range(1, MR_EXPORT_PER_MINUTE) as $_) {
            $this->get(mrExportUrl($this->patient));
        }

        $this->getJson(mrExportUrl($this->patient))->assertStatus(429);

        Passport::actingAs($this->owner);

        $this->get(mrExportUrl($this->patient))->assertOk();
    });

    it('acumula o teto por hora através dos minutos, sem zerar a cada virada de minuto', function (): void {
        Passport::actingAs($this->admin);

        foreach (range(1, MR_EXPORT_PER_HOUR / MR_EXPORT_PER_MINUTE) as $minute) {
            $this->travelTo(CarbonImmutable::parse('2030-01-15 02:30:00', 'UTC')->addMinutes($minute));

            foreach (range(1, MR_EXPORT_PER_MINUTE) as $_) {
                $this->get(mrExportUrl($this->patient))->assertOk();
            }
        }

        $this->travelTo(CarbonImmutable::parse('2030-01-15 02:40:00', 'UTC'));

        $this->getJson(mrExportUrl($this->patient))->assertStatus(429);
    });

    it('não bloqueia a exportação financeira do mesmo usuário ao estourar a cota do prontuário', function (): void {
        Passport::actingAs($this->admin);

        foreach (range(1, MR_EXPORT_PER_MINUTE) as $_) {
            $this->get(mrExportUrl($this->patient));
        }

        $this->getJson(mrExportUrl($this->patient))->assertStatus(429);

        $this->get('/api/v1/financial/export?period=2030-01')->assertOk();
    });
});

describe('GET /api/v1/clients/{client}/medical-record.pdf — auditoria', function (): void {
    it('registra uma única exportação no log do prontuário, com o paciente como alvo e o ator como autor', function (): void {
        Passport::actingAs($this->admin);

        $this->get(mrExportUrl($this->patient))->assertOk();

        $entries = mrExportAuditEntries();

        expect($entries)->toHaveCount(1)
            ->and($entries[0])
            ->description->toBe('medical_record.exported')
            ->subject_type->toBe($this->patient->getMorphClass())
            ->subject_id->toBe($this->patient->id)
            ->causer_type->toBe($this->admin->getMorphClass())
            ->causer_id->toBe($this->admin->id);
    });

    it('guarda só as contagens de sessões, alertas e anotações, sem dado pessoal, texto clínico nem nome de arquivo', function (): void {
        mrExportRecord($this->oldest, ['notes' => 'Pele reagiu bem.']);
        mrExportRecord($this->latest, ['notes' => 'Retorno em 15 dias.']);
        ClientAlert::factory()->allergy()->create([
            'clinic_id' => $this->clinic->id,
            'client_id' => $this->patient->id,
            'description' => 'Dipirona.',
        ]);
        foreach (['Prefere horários pela manhã.', 'Pediu nota fiscal.', 'Indicou a irmã.'] as $content) {
            ClientNote::factory()->create([
                'clinic_id' => $this->clinic->id,
                'client_id' => $this->patient->id,
                'author_id' => $this->admin->id,
                'content' => $content,
            ]);
        }

        Passport::actingAs($this->admin);

        $this->get(mrExportUrl($this->patient))->assertOk();

        $properties = mrExportAuditEntries()->sole()->properties->toArray();
        ksort($properties);

        $row = implode("\n", array_map(
            fn (mixed $value): string => (string) $value,
            (array) DB::table('activity_log')->where('log_name', 'medical-records')->sole(),
        ));

        expect($properties)->toBe(['alerts' => 1, 'notes' => 3, 'sessions' => 2])
            ->and($row)
            ->not->toContain('Maria Souza')
            ->not->toContain('52998224725')
            ->not->toContain('529.982.247-25')
            ->not->toContain('Pele reagiu bem.')
            ->not->toContain('Dipirona.')
            ->not->toContain('Prefere horários pela manhã.')
            ->not->toContain('prontuario-');
    });

    it('não registra exportação recusada', function (Closure $scenario): void {
        [$actor, $target, $status] = $scenario->call($this);

        if ($actor !== null) {
            Passport::actingAs($actor);
        }

        $this->getJson("/api/v1/clients/{$target}/medical-record.pdf")->assertStatus($status);

        expect(mrExportAuditEntries())->toBeEmpty();
    })->with([
        'sem autenticação' => [fn (): array => [null, $this->patient->id, 401]],
        'papel sem acesso ao prontuário' => [fn (): array => [$this->receptionist, $this->patient->id, 403]],
        'paciente de outra clínica' => [fn (): array => [$this->admin, $this->foreignPatient->id, 404]],
        'profissional que não atendeu o paciente' => [fn (): array => [$this->colleague, $this->patient->id, 404]],
    ]);

    it('não entrega o PDF quando o registro de auditoria falha', function (): void {
        $this->mock(MedicalRecordAuditRepositoryInterface::class)
            ->shouldReceive('recordExport')
            ->andThrow(new RuntimeException('activity_log indisponível'));

        Passport::actingAs($this->admin);

        $response = $this->get(mrExportUrl($this->patient));

        expect($response->getStatusCode())->toBe(500)
            ->and($response->headers->has('Content-Disposition'))->toBeFalse()
            ->and($response->getContent())->not->toBe(FakePdfRenderer::CONTENTS);
    });
});

describe('renderização da view do prontuário', function (): void {
    it('escapa HTML do texto clínico e preserva os acentos', function (): void {
        $html = view('pdf.medical-record', mrExportViewData([
            'alerts' => [['type' => 'Alergia', 'description' => '<b>Dipirona</b>']],
            'sessions' => [[
                'date' => '09/01/2030 22:00',
                'procedure' => 'Peeling Químico',
                'professional' => 'Bruno',
                'finalized' => true,
                'status' => 'Finalizado',
                'notes' => '<script>alert(1)</script> reação à loção',
                'skin_observations' => [],
                'applied_products' => ['Ácido glicólico'],
                'addenda' => [['author' => 'Carla', 'date' => '10/01/2030 08:00', 'notes' => '<img src=x onerror=alert(2)>']],
            ]],
            'notes' => [['author' => 'Ana', 'date' => '11/01/2030 22:00', 'content' => '<iframe src="x"></iframe>']],
        ]))->render();

        expect($html)
            ->not->toContain('<script>alert(1)</script>')
            ->not->toContain('<b>Dipirona</b>')
            ->not->toContain('<img src=x')
            ->not->toContain('<iframe')
            ->toContain('&lt;script&gt;alert(1)&lt;/script&gt; reação à loção')
            ->toContain('Maria Conceição')
            ->toContain('Peeling Químico')
            ->toContain('Ácido glicólico');
    });

    it('traz o cabeçalho da marca, a clínica e a emissão no cabeçalho e no rodapé, o aviso de dado de saúde e o contador de página', function (): void {
        $html = view('pdf.medical-record', mrExportViewData())->render();

        expect(html_entity_decode($html))->toContain('✦')
            ->and(strip_tags($html))->toContain('Luxclin')
            ->and(substr_count($html, 'Clínica Aurora'))->toBe(2)
            ->and(substr_count($html, '14/01/2030 23:30'))->toBe(2)
            ->and($html)->toContain('Documento com dados de saúde, de uso restrito ao atendimento do paciente.')
            ->and($html)->toMatch('/content:\s*"Página "\s*counter\(page\)/');
    });

    it('escapa o nome da clínica no cabeçalho e no rodapé', function (): void {
        $html = view('pdf.medical-record', mrExportViewData(['clinic' => ['name' => '<b>X</b> & Y']]))->render();

        expect($html)->not->toContain('<b>X</b>')
            ->and(substr_count($html, '&lt;b&gt;X&lt;/b&gt; &amp; Y'))->toBe(2);
    });

    it('renderiza outro documento com o mesmo layout sem os dados do prontuário', function (): void {
        View::addNamespace('fixtures', base_path('tests/Support/views'));

        $html = view('fixtures::pdf.minimal-document', ['issuer' => 'Clínica Aurora', 'issuedAt' => '14/01/2030 23:30'])->render();

        expect(strip_tags($html))->toContain('Luxclin')
            ->toContain('Extrato de teste')
            ->toContain('Conteúdo do documento de teste.')
            ->and(substr_count($html, 'Clínica Aurora'))->toBe(2)
            ->and($html)->not->toContain('dados de saúde');
    });

    it('aplica os estilos exclusivos do prontuário dentro do style dele e deixa o layout só com a base', function (): void {
        View::addNamespace('fixtures', base_path('tests/Support/views'));

        $record = view('pdf.medical-record', mrExportViewData())->render();
        $minimal = view('fixtures::pdf.minimal-document', ['issuer' => 'Clínica Aurora', 'issuedAt' => '14/01/2030 23:30'])->render();

        expect($record)->toMatch('/<style>[^<]*\.addendum\s*\{[^<]*<\/style>/')
            ->toMatch('/<style>[^<]*\.badge-done\s*\{[^<]*<\/style>/')
            ->and($minimal)->toMatch('/<style>[^<]*\.panel\s*\{[^<]*<\/style>/')
            ->not->toContain('.addendum')
            ->not->toContain('.badge-done')
            ->not->toContain('.entry-head');
    });

    it('entrega um PDF de verdade pelo renderizador registrado no container', function (): void {
        $this->app->forgetInstance(PdfRendererInterface::class);

        Passport::actingAs($this->admin);

        expect($this->get(mrExportUrl($this->patient))->assertOk()->getContent())->toStartWith('%PDF');
    });
});
