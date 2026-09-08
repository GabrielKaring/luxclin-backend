<?php

declare(strict_types=1);

use App\Enums\Weekday;
use App\Models\Clinic;
use App\Models\User;
use App\Services\Mail\Contracts\MxResolverInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->clinic = Clinic::factory()->create();

    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);

    $this->admin = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
    $this->admin->assignRole('admin');
});

/**
 * Todas as mensagens de `details`, achatadas numa lista só.
 *
 * O corpo de erro traz as chaves com ponto literal no topo
 * (`business_hours.0.opening_time`), então nada aqui pode navegar por caminho.
 *
 * @return list<string>
 */
function allValidationMessages(TestResponse $response): array
{
    $messages = [];

    foreach ((array) $response->json('details') as $field) {
        foreach ((array) $field as $message) {
            $messages[] = $message;
        }
    }

    return $messages;
}

/**
 * Grade semanal completa dos sete dias, aberta na janela padrão, com ajustes
 * por índice de dia.
 *
 * @param  array<int, array<string, mixed>>  $overrides
 * @return list<array<string, mixed>>
 */
function weekGrid(array $overrides = []): array
{
    $grid = array_map(fn (Weekday $day): array => [
        'weekday' => $day->value,
        'is_open' => true,
        'opening_time' => '08:00',
        'closing_time' => '18:00',
    ], Weekday::cases());

    foreach ($overrides as $weekday => $override) {
        $grid[$weekday] = array_merge($grid[$weekday], $override);
    }

    return array_values($grid);
}

// ─── Nenhum 422 pode devolver a chave de tradução crua ───────────────────────

describe('mensagem de regra nativa nunca vaza a chave de tradução', function (): void {
    it('devolve texto traduzido em todas as mensagens do 422', function (string $method, string $uri, array $payload): void {
        Passport::actingAs($this->admin);

        $response = $this->json($method, $uri, $payload)->assertUnprocessable();

        $messages = allValidationMessages($response);

        // Sem isso o teste passaria de graça num 422 sem detalhes.
        expect($messages)->not->toBeEmpty();

        foreach ($messages as $message) {
            expect($message)->toBeString()
                ->and($message)->not->toStartWith('validation.')
                ->and($message)->not->toContain('validation.');
        }
    })->with([
        'configuração da clínica sem corpo nenhum' => [
            'put', '/api/v1/clinic/settings', [],
        ],
        'janela única fora do formato' => [
            'put', '/api/v1/clinic/settings', ['opening_time' => '8h', 'closing_time' => 'meio-dia'],
        ],
        'fuso inexistente' => [
            'put', '/api/v1/clinic/settings', ['timezone' => 'Foo/Bar', 'opening_time' => '08:00', 'closing_time' => '18:00'],
        ],
        'grade semanal quebrada em vários campos' => [
            'put', '/api/v1/clinic/settings', ['business_hours' => [
                ['weekday' => 0, 'is_open' => true],
                ['weekday' => 9, 'is_open' => 'talvez', 'opening_time' => '08:00', 'closing_time' => '18:00'],
                ['weekday' => 1, 'is_open' => true, 'opening_time' => 'cedo', 'closing_time' => '18:00'],
                ['weekday' => 1, 'is_open' => true, 'opening_time' => '08:00', 'closing_time' => '18:00'],
            ]],
        ],
        'grade que não é array' => [
            'put', '/api/v1/clinic/settings', ['business_hours' => 'segunda a sexta'],
        ],
        'cliente sem campo obrigatório nenhum' => [
            'post', '/api/v1/clients', [],
        ],
        'cliente com tipos errados em todos os campos' => [
            'post', '/api/v1/clients', [
                'full_name' => str_repeat('a', 300),
                'cpf' => str_repeat('9', 30),
                'birth_date' => 'ontem',
                'phone' => str_repeat('9', 40),
                'email' => 'nao-e-email',
                'gender' => 'indefinido',
                'notes' => str_repeat('a', 1200),
            ],
        ],
        'data de nascimento no futuro' => [
            'post', '/api/v1/clients', [
                'full_name' => 'Maria Souza',
                'cpf' => '111.444.777-35',
                'birth_date' => '2999-01-01',
                'phone' => '48999990000',
                'gender' => 'female',
            ],
        ],
    ]);
});

// ─── Grade semanal: mensagem legível, chave técnica ──────────────────────────

describe('grade semanal fala a língua da recepção', function (): void {
    it('exige o horário do dia atendido com a mensagem legível na chave técnica', function (): void {
        Passport::actingAs($this->admin);

        $details = $this->putJson('/api/v1/clinic/settings', [
            'business_hours' => weekGrid([
                0 => ['is_open' => true, 'opening_time' => null, 'closing_time' => null],
            ]),
        ])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'VALIDATION_ERROR')
            ->json('details');

        // A chave continua técnica: é por ela que o formulário do front acha o campo.
        expect($details)->toHaveKey('business_hours.0.opening_time')
            ->and($details)->toHaveKey('business_hours.0.closing_time');

        // O texto, não. Ele vai para a tela da recepcionista.
        expect($details['business_hours.0.opening_time'])
            ->toBe(['O campo horário de abertura é obrigatório quando atendimento no dia for true.'])
            ->and($details['business_hours.0.closing_time'])
            ->toBe(['O campo horário de fechamento é obrigatório quando atendimento no dia for true.']);
    });

    it('nomeia o dia atendido pelo rótulo humano, nunca pelo nome do campo', function (): void {
        Passport::actingAs($this->admin);

        $details = $this->putJson('/api/v1/clinic/settings', [
            'business_hours' => weekGrid([
                4 => ['is_open' => true, 'opening_time' => null],
            ]),
        ])
            ->assertUnprocessable()
            ->json('details');

        $message = $details['business_hours.4.opening_time'][0];

        expect($message)->not->toContain('business_hours')
            ->not->toContain('opening_time')
            ->not->toContain('is_open')
            ->and($message)->toContain('horário de abertura')
            ->and($message)->toContain('atendimento no dia');
    });

    it('traduz também as regras nativas de tipo e faixa do dia', function (): void {
        Passport::actingAs($this->admin);

        $details = $this->putJson('/api/v1/clinic/settings', [
            'business_hours' => weekGrid([
                2 => ['is_open' => 'talvez'],
                5 => ['weekday' => 9],
            ]),
        ])
            ->assertUnprocessable()
            ->json('details');

        expect($details['business_hours.2.is_open'])
            ->toBe(['O campo atendimento no dia deve ser verdadeiro ou falso.'])
            ->and($details['business_hours.5.weekday'])
            ->toBe(['O campo dia da semana deve estar entre 0 e 6.']);
    });
});

// ─── Payload legado: `:values` também sai legível ────────────────────────────

describe('janela única legada', function (): void {
    it('cobra abertura e fechamento citando a grade pelo rótulo humano', function (): void {
        Passport::actingAs($this->admin);

        $details = $this->putJson('/api/v1/clinic/settings', [])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'VALIDATION_ERROR')
            ->json('details');

        expect($details['opening_time'])
            ->toBe(['O campo horário de abertura é obrigatório quando grade de funcionamento não é enviado.'])
            ->and($details['closing_time'])
            ->toBe(['O campo horário de fechamento é obrigatório quando grade de funcionamento não é enviado.']);
    });

    it('cobra o par da janela citando o campo irmão pelo rótulo humano', function (): void {
        Passport::actingAs($this->admin);

        // Com a grade no corpo o `required_without` já está satisfeito; o que
        // sobra é a metade solta da janela legada.
        $details = $this->putJson('/api/v1/clinic/settings', [
            'opening_time' => '09:00',
            'business_hours' => weekGrid(),
        ])
            ->assertUnprocessable()
            ->json('details');

        expect($details['closing_time'])
            ->toBe(['O campo horário de fechamento é obrigatório quando horário de abertura é enviado.']);
    });
});

// ─── Regras próprias do projeto seguem com o texto que já tinham ─────────────

describe('regras de app/Rules mantêm o texto exato', function (): void {
    it('mantém o texto do passo de 30 minutos na janela legada e na grade', function (): void {
        Passport::actingAs($this->admin);

        $expected = ['O horário deve estar em intervalos de 30 minutos (ex.: 08:00 ou 08:30).'];

        $this->putJson('/api/v1/clinic/settings', ['opening_time' => '08:15', 'closing_time' => '18:00'])
            ->assertUnprocessable()
            ->assertJsonPath('details.opening_time', $expected);

        $details = $this->putJson('/api/v1/clinic/settings', [
            'business_hours' => weekGrid([3 => ['closing_time' => '17:45']]),
        ])->assertUnprocessable()->json('details');

        expect($details['business_hours.3.closing_time'])->toBe($expected);
    });

    it('mantém o texto do fechamento anterior à abertura na janela legada e na grade', function (): void {
        Passport::actingAs($this->admin);

        $expected = ['O horário de fechamento deve ser posterior ao de abertura.'];

        $this->putJson('/api/v1/clinic/settings', ['opening_time' => '18:00', 'closing_time' => '08:00'])
            ->assertUnprocessable()
            ->assertJsonPath('details.closing_time', $expected);

        $details = $this->putJson('/api/v1/clinic/settings', [
            'business_hours' => weekGrid([1 => ['opening_time' => '18:00', 'closing_time' => '09:00']]),
        ])->assertUnprocessable()->json('details');

        expect($details['business_hours.1.closing_time'])->toBe($expected);
    });

    it('mantém o texto da semana inteira fechada', function (): void {
        Passport::actingAs($this->admin);

        $closed = weekGrid(array_fill_keys(range(0, 6), [
            'is_open' => false,
            'opening_time' => null,
            'closing_time' => null,
        ]));

        $this->putJson('/api/v1/clinic/settings', ['business_hours' => $closed])
            ->assertUnprocessable()
            ->assertJsonPath('details.business_hours', ['A clínica precisa atender em pelo menos um dia da semana.']);
    });

    it('mantém o texto do CPF inválido', function (): void {
        Passport::actingAs($this->admin);

        $this->postJson('/api/v1/clients', [
            'full_name' => 'CPF Inválido',
            'cpf' => '111.111.111-11',
            'birth_date' => '1990-05-20',
            'phone' => '48999990000',
            'gender' => 'female',
        ])
            ->assertUnprocessable()
            ->assertJsonPath('details.cpf', ['O cpf informado não é um CPF válido.']);
    });

    it('mantém o texto do domínio de e-mail sem servidor de e-mail, nomeando o domínio', function (): void {
        app(MxResolverInterface::class)->withoutMx('semmx.app.br');

        Passport::actingAs($this->admin);

        $this->postJson('/api/v1/users', [
            'name' => 'Sem Entrega',
            'email' => 'novo@semmx.app.br',
            'role' => 'receptionist',
        ])
            ->assertUnprocessable()
            ->assertJsonPath('details.email', [
                'O domínio semmx.app.br não recebe e-mail. Confira se o endereço está escrito corretamente.',
            ]);
    });

    it('mantém o texto do e-mail já em uso', function (): void {
        $existing = User::factory()->create([
            'clinic_id' => $this->clinic->id,
            'cpf' => '11144477735',
            'email' => 'reuso@email.com',
            'is_active' => true,
        ]);
        $existing->assignRole('client');

        Passport::actingAs($this->admin);

        $this->postJson('/api/v1/clients', [
            'full_name' => 'Novo Cliente',
            'cpf' => '529.982.247-25',
            'birth_date' => '1990-05-20',
            'phone' => '48999990000',
            'email' => 'reuso@email.com',
            'gender' => 'female',
        ])
            ->assertUnprocessable()
            ->assertJsonPath('details.email', ['Este e-mail já está em uso.']);
    });
});
