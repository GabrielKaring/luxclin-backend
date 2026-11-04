<?php

declare(strict_types=1);

use App\Enums\BillingInterval;
use App\Enums\OnboardingStep;
use App\Enums\PaymentReversal;
use App\Enums\PlanCode;
use App\Exceptions\PaymentGatewayUnavailableException;
use App\Models\BillingCheckout;
use App\Models\BillingPayment;
use App\Models\BillingPrice;
use App\Models\Clinic;
use App\Models\ClinicSubscription;
use App\Models\User;
use Database\Seeders\BillingPriceSeeder;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\CheckoutSettledAfterRead;
use Tests\Support\FakeAbacatePay;
use Tests\Support\WeeklyScheduleFixtures;

uses(RefreshDatabase::class);

const CHECKOUT_NOW = '2026-10-13T12:00:00.000000Z';

const CHECKOUT_RETURN_URL = 'https://app.luxclin.test/billing/return';

const CHECKOUT_PENDING_URL = 'https://app.abacatepay.com/pay/bill_pendente0000000000000001';

beforeEach(function (): void {
    $this->travelTo(Carbon::parse(CHECKOUT_NOW));
    $this->gateway = FakeAbacatePay::install();
    $this->seed(BillingPriceSeeder::class);

    $this->products = BillingPrice::query()->get()->mapWithKeys(function (BillingPrice $price): array {
        $productId = $this->gateway->withProduct(
            $price->external_id,
            $price->amount_cents,
            $price->interval === BillingInterval::Monthly ? 'MONTHLY' : 'ANNUALLY',
        );
        $price->update(['gateway_product_id' => $productId]);

        return [$price->external_id => $productId];
    })->all();
});

function checkoutOwnerOf(Clinic $clinic): User
{
    app(PermissionRegistrar::class)->setPermissionsTeamId($clinic->id);

    $owner = User::factory()->create(['clinic_id' => $clinic->id, 'is_active' => true]);
    $owner->assignRole('owner');

    return $owner;
}

function checkoutActingAsOwnerOf(Clinic $clinic): User
{
    $owner = checkoutOwnerOf($clinic);
    Passport::actingAs($owner);

    return $owner;
}

function checkoutGatewaySubscription(Clinic $clinic, array $attributes = []): ClinicSubscription
{
    return ClinicSubscription::factory()->gateway()->create(['clinic_id' => $clinic->id, ...$attributes]);
}

function checkoutPendingFor(Clinic $clinic, string $externalId): BillingCheckout
{
    return BillingCheckout::factory()
        ->forPrice(BillingPrice::query()->where('external_id', $externalId)->firstOrFail())
        ->create(['clinic_id' => $clinic->id, 'gateway_checkout_id' => 'bill_pendente0000000000000001', 'url' => CHECKOUT_PENDING_URL]);
}

function checkoutGatewayBodies(string $path): array
{
    return array_values(array_map(
        fn (array $call): array => $call[2],
        array_filter(FakeAbacatePay::calls(), fn (array $call): bool => $call[1] === $path),
    ));
}

describe('planos à venda', function (): void {
    it('lista os três planos com os preços em centavos que a clínica pagaria, sem nunca recomendar o premium', function (Closure $clinic, array $essencial, array $profissional, ?string $recommended): void {
        checkoutActingAsOwnerOf($clinic());

        $this->getJson('/api/v1/billing/plans')
            ->assertOk()
            ->assertExactJson(['data' => [
                [
                    'code' => 'essencial',
                    'name' => 'Essencial',
                    'modules' => [],
                    'recommended' => $recommended === 'essencial',
                    'prices' => [
                        ['interval' => 'monthly', 'amount_cents' => $essencial[0]],
                        ['interval' => 'annual', 'amount_cents' => $essencial[1]],
                    ],
                ],
                [
                    'code' => 'profissional',
                    'name' => 'Profissional',
                    'modules' => ['financial', 'client_portal'],
                    'recommended' => $recommended === 'profissional',
                    'prices' => [
                        ['interval' => 'monthly', 'amount_cents' => $profissional[0]],
                        ['interval' => 'annual', 'amount_cents' => $profissional[1]],
                    ],
                ],
                [
                    'code' => 'premium',
                    'name' => 'Premium',
                    'modules' => ['financial', 'client_portal', 'predictive_analytics'],
                    'recommended' => false,
                    'prices' => [
                        ['interval' => 'monthly', 'amount_cents' => 49700],
                        ['interval' => 'annual', 'amount_cents' => 496800],
                    ],
                ],
            ]]);
    })->with([
        'clínica em teste sem uso do financeiro' => [fn () => Clinic::factory()->trial()->create(), [12700, 127200], [17700, 177600], 'essencial'],
        'fundadora em teste, que paga o premium cheio' => [fn () => Clinic::factory()->trial()->founder()->create(), [6350, 63600], [8850, 88800], 'essencial'],
        'fundadora suspensa por falta de pagamento' => [function (): Clinic {
            $clinic = Clinic::factory()->founder()->create();
            checkoutGatewaySubscription($clinic, ['current_period_end' => now()->subDays(10)]);

            return $clinic;
        }, [12700, 127200], [17700, 177600], null],
    ]);
});

describe('abertura do checkout', function (): void {
    it('devolve a URL do gateway e pede a assinatura no cartão em uma parcela, com retentativas, a clínica no metadata e o retorno para o frontend', function (bool $founder, string $plan, string $externalId): void {
        $clinic = Clinic::factory()->trial()->create(['founder_pricing' => $founder]);
        $owner = checkoutActingAsOwnerOf($clinic);

        $response = $this->postJson('/api/v1/billing/checkout', ['plan' => $plan, 'interval' => 'monthly'])
            ->assertCreated();

        $customer = checkoutGatewayBodies('/customers/create');
        $checkout = checkoutGatewayBodies('/subscriptions/create');

        expect($customer)->toHaveCount(1)
            ->and($customer[0])->toMatchArray(['taxId' => $clinic->document, 'email' => $owner->email])
            ->and($checkout)->toHaveCount(1)
            ->and($checkout[0])->toMatchArray([
                'items' => [['id' => $this->products[$externalId], 'quantity' => 1]],
                'methods' => ['CARD'],
                'card' => ['maxInstallments' => 1],
                'retryPolicy' => ['maxRetry' => 4, 'retryEvery' => 2],
                'metadata' => ['clinic_id' => $clinic->id, 'purpose' => 'new'],
                'returnUrl' => CHECKOUT_RETURN_URL,
                'completionUrl' => CHECKOUT_RETURN_URL,
            ])
            ->and($response->json('data'))->toBe(['checkout_url' => 'https://app.abacatepay.com/pay/bill_teste0000000000000000001']);
    })->with([
        'preço regular' => [false, 'profissional', 'luxclin-profissional-mensal-v2'],
        'preço de fundadora' => [true, 'profissional', 'luxclin-profissional-mensal-fundadora-v2'],
        'premium da fundadora, pelo preço cheio' => [true, 'premium', 'luxclin-premium-mensal-v1'],
    ]);

    it('devolve o mesmo checkout pendente ao pedir de novo o mesmo plano e ciclo, sem chamar o gateway', function (): void {
        checkoutActingAsOwnerOf(Clinic::factory()->trial()->create());
        $payload = ['plan' => 'profissional', 'interval' => 'monthly'];

        $first = $this->postJson('/api/v1/billing/checkout', $payload)->assertCreated()->json('data.checkout_url');
        $callsAfterFirst = count(FakeAbacatePay::calls());

        $this->postJson('/api/v1/billing/checkout', $payload)
            ->assertCreated()
            ->assertJsonPath('data.checkout_url', $first);

        expect(FakeAbacatePay::calls())->toHaveCount($callsAfterFirst);
    });

    it('apaga no gateway o checkout pendente de outro ciclo antes de criar o novo', function (): void {
        checkoutActingAsOwnerOf(Clinic::factory()->trial()->create());

        $this->postJson('/api/v1/billing/checkout', ['plan' => 'profissional', 'interval' => 'monthly'])->assertCreated();
        $second = $this->postJson('/api/v1/billing/checkout', ['plan' => 'profissional', 'interval' => 'annual'])
            ->assertCreated()
            ->json('data.checkout_url');

        $paths = FakeAbacatePay::callPaths();
        $deleteAt = array_search('POST /subscriptions/checkouts/delete', $paths, true);
        $lastCreateAt = array_search('POST /subscriptions/create', array_reverse($paths, true), true);

        expect(checkoutGatewayBodies('/subscriptions/checkouts/delete'))->toBe([['id' => 'bill_teste0000000000000000001']])
            ->and($deleteAt)->toBeLessThan($lastCreateAt)
            ->and($second)->toBe('https://app.abacatepay.com/pay/bill_teste0000000000000000002');

        $this->getJson('/api/v1/billing/subscription')
            ->assertJsonPath('data.pending_checkout.checkout_url', $second)
            ->assertJsonPath('data.pending_checkout.interval', 'annual');
    });

    it('decide pela situação nova do pendente que o webhook concluiu entre a leitura e o descarte, sem apagá-lo no gateway', function (array $settledAs, int $status, int $created): void {
        $clinic = Clinic::factory()->trial()->create();
        $pending = checkoutPendingFor($clinic, 'luxclin-profissional-anual-v2');
        checkoutActingAsOwnerOf($clinic);
        CheckoutSettledAfterRead::bind($settledAs);

        $this->postJson('/api/v1/billing/checkout', ['plan' => 'profissional', 'interval' => 'monthly'])->assertStatus($status);

        expect($pending->fresh()->status->value)->toBe($settledAs['status'])
            ->and(checkoutGatewayBodies('/subscriptions/checkouts/delete'))->toBe([])
            ->and(checkoutGatewayBodies('/subscriptions/create'))->toHaveCount($created);
    })->with([
        'pago: conflito sem checkout novo' => [['status' => 'paid'], 409, 0],
        'descartado: conflito sem checkout novo' => [['status' => 'discarded', 'discarded_at' => CHECKOUT_NOW], 409, 0],
        'recusado: abre o checkout novo' => [['status' => 'rejected'], 201, 1],
    ]);

    it('responde indisponível e mantém o pendente aberto, sem criar outro, quando o gateway falha ao apagá-lo na troca de ciclo', function (): void {
        $clinic = Clinic::factory()->trial()->create();
        $pending = checkoutPendingFor($clinic, 'luxclin-profissional-anual-v2');
        checkoutActingAsOwnerOf($clinic);
        $this->gateway->failWith(500);

        $this->postJson('/api/v1/billing/checkout', ['plan' => 'profissional', 'interval' => 'monthly'])
            ->assertStatus(503)
            ->assertJsonPath('code', 'SERVICE_UNAVAILABLE');

        expect($pending->fresh()->status->value)->toBe('pending')
            ->and($pending->fresh()->discarded_at)->toBeNull()
            ->and(checkoutGatewayBodies('/subscriptions/checkouts/delete'))->toBe([['id' => $pending->gateway_checkout_id]])
            ->and(checkoutGatewayBodies('/subscriptions/create'))->toBe([]);
    });

    it('recusa com conflito, sem chamar o gateway, a clínica com assinatura paga ativa e sem cancelamento agendado', function (): void {
        $clinic = Clinic::factory()->create();
        checkoutGatewaySubscription($clinic);
        checkoutActingAsOwnerOf($clinic);

        $this->postJson('/api/v1/billing/checkout', ['plan' => 'essencial', 'interval' => 'monthly'])
            ->assertStatus(409)
            ->assertJsonPath('code', 'RESOURCE_CONFLICT');

        expect(FakeAbacatePay::calls())->toBe([]);
    });

    it('aceita o checkout fora da assinatura paga ativa, com a finalidade de cada caso', function (Closure $clinic, string $purpose): void {
        checkoutActingAsOwnerOf($clinic());

        $this->postJson('/api/v1/billing/checkout', ['plan' => 'essencial', 'interval' => 'annual'])->assertCreated();

        expect(checkoutGatewayBodies('/subscriptions/create')[0]['metadata']['purpose'])->toBe($purpose);
    })->with([
        'assinatura manual vigente' => [fn () => Clinic::factory()->subscribed(PlanCode::Profissional)->create(), 'new'],
        'assinatura paga com cancelamento agendado' => [function (): Clinic {
            $clinic = Clinic::factory()->create();
            checkoutGatewaySubscription($clinic, ['canceled_at' => now()->subDay()]);

            return $clinic;
        }, 'reactivation'],
        'assinatura cancelada e clínica já bloqueada' => [function (): Clinic {
            $clinic = Clinic::factory()->create();
            checkoutGatewaySubscription($clinic, ['canceled_at' => now()->subDays(60), 'current_period_end' => now()->subDays(40)]);

            return $clinic;
        }, 'reactivation'],
        'assinatura viva no gateway, em atraso na tolerância' => [fn (): Clinic => tap(Clinic::factory()->create(), fn (Clinic $clinic) => checkoutGatewaySubscription($clinic, ['current_period_end' => now()->subDays(2)])), 'regularization'],
        'assinatura viva no gateway, suspensa' => [fn (): Clinic => tap(Clinic::factory()->create(['access_status' => 'suspended']), fn (Clinic $clinic) => checkoutGatewaySubscription($clinic, ['current_period_end' => now()->subDays(10)])), 'regularization'],
        'assinatura viva no gateway, bloqueada' => [fn (): Clinic => tap(Clinic::factory()->create(['access_status' => 'blocked']), fn (Clinic $clinic) => checkoutGatewaySubscription($clinic, ['current_period_end' => now()->subDays(40)])), 'regularization'],
    ]);

    it('recusa a entrada inválida sem chamar o gateway', function (array $attributes, array $payload, string $field, ?string $message): void {
        checkoutActingAsOwnerOf(Clinic::factory()->trial()->create($attributes));

        $response = $this->postJson('/api/v1/billing/checkout', $payload)
            ->assertUnprocessable()
            ->assertJsonPath('code', 'VALIDATION_ERROR')
            ->assertJsonValidationErrorFor($field, 'details');

        if ($message !== null) {
            $response->assertJsonPath("details.{$field}", [$message]);
        }

        expect(FakeAbacatePay::calls())->toBe([]);
    })->with([
        'plano inexistente' => [[], ['plan' => 'enterprise', 'interval' => 'monthly'], 'plan', 'O valor do campo plano é inválido.'],
        'ciclo inexistente' => [[], ['plan' => 'essencial', 'interval' => 'weekly'], 'interval', null],
        'clínica sem CNPJ' => [['document' => null], ['plan' => 'essencial', 'interval' => 'monthly'], 'document', null],
    ]);

    it('responde indisponível sem deixar checkout pendente quando o gateway não entrega um checkout válido', function (Closure $arrange): void {
        checkoutActingAsOwnerOf(Clinic::factory()->trial()->create());
        $arrange($this->gateway);

        $this->postJson('/api/v1/billing/checkout', ['plan' => 'profissional', 'interval' => 'monthly'])
            ->assertStatus(503)
            ->assertJsonPath('code', 'SERVICE_UNAVAILABLE');

        $this->getJson('/api/v1/billing/subscription')->assertOk()->assertExactJson(['data' => null]);
    })->with([
        'gateway fora do ar' => [fn (FakeAbacatePay $gateway) => $gateway->failWith(500)],
        'resposta do outro ambiente do gateway' => [fn (FakeAbacatePay $gateway) => $gateway->answerFromOtherEnvironment()],
        'preço ainda sem produto no gateway' => [fn () => BillingPrice::query()->where('external_id', 'luxclin-profissional-mensal-v2')->update(['gateway_product_id' => null])],
    ]);

    it('não expõe a chave da API na resposta nem no log quando o gateway falha', function (): void {
        checkoutActingAsOwnerOf(Clinic::factory()->trial()->create());
        $this->gateway->failWith(500);
        $logged = captureLogLines();

        $body = $this->postJson('/api/v1/billing/checkout', ['plan' => 'profissional', 'interval' => 'monthly'])
            ->assertStatus(503)
            ->getContent();

        expect($logged())->not->toBe('')
            ->and($logged().$body)->not->toContain(substr(FakeAbacatePay::API_KEY, 0, 15));
    });

    it('recusa o checkout da clínica que não concluiu o cadastro', function (): void {
        checkoutActingAsOwnerOf(Clinic::factory()->trial()->create([
            'onboarding_step' => OnboardingStep::ClinicSetup,
            'onboarding_completed_at' => null,
        ]));

        $this->postJson('/api/v1/billing/checkout', ['plan' => 'essencial', 'interval' => 'monthly'])
            ->assertForbidden()
            ->assertJsonPath('code', 'ONBOARDING_INCOMPLETE');

        expect(FakeAbacatePay::calls())->toBe([]);
    });
});

describe('situação da assinatura', function (): void {
    it('devolve a situação com o plano e o estado efetivos e o checkout pendente', function (Closure $clinic, array $expected): void {
        checkoutActingAsOwnerOf($clinic());

        $this->getJson('/api/v1/billing/subscription')
            ->assertOk()
            ->assertExactJson(['data' => [
                'cancel_at_period_end' => false,
                'scheduled_change' => null,
                'payments' => [],
                ...$expected,
            ]]);
    })->with([
        'teste gratuito com checkout pendente' => [function (): Clinic {
            $clinic = Clinic::factory()->trial()->create();
            checkoutPendingFor($clinic, 'luxclin-profissional-anual-v2');

            return $clinic;
        }, [
            'plan' => 'profissional',
            'interval' => null,
            'status' => 'trial',
            'current_period_end' => null,
            'pending_checkout' => [
                'checkout_url' => CHECKOUT_PENDING_URL,
                'plan' => 'profissional',
                'interval' => 'annual',
                'created_at' => CHECKOUT_NOW,
            ],
        ]],
        'assinatura legada sem checkout pendente' => [fn () => tap(Clinic::factory()->create(), fn (Clinic $clinic) => ClinicSubscription::factory()->legacy()->create(['clinic_id' => $clinic->id])), [
            'plan' => 'premium',
            'interval' => null,
            'status' => 'active',
            'current_period_end' => null,
            'pending_checkout' => null,
        ]],
    ]);

    it('lista os pagamentos da clínica do mais recente para o mais antigo, sem os de outra clínica', function (): void {
        $clinic = Clinic::factory()->create();
        $subscription = checkoutGatewaySubscription($clinic);
        BillingPayment::factory()->create(['clinic_subscription_id' => $subscription->id, 'paid_at' => now()->subMonths(3), 'reversal' => PaymentReversal::Chargeback, 'reversed_at' => now()->subDays(10)]);
        BillingPayment::factory()->create(['clinic_subscription_id' => $subscription->id, 'paid_at' => now()->subMonths(2), 'amount_cents' => 14700, 'reversal' => PaymentReversal::Refund, 'reversed_at' => now()->subDays(10)]);
        BillingPayment::factory()->create(['clinic_subscription_id' => $subscription->id, 'paid_at' => now()->subMonth(), 'receipt_url' => 'https://app.abacatepay.com/receipt/rcpt_0001']);
        BillingPayment::factory()->create(['clinic_subscription_id' => checkoutGatewaySubscription(Clinic::factory()->create())->id, 'paid_at' => now()->subDays(5)]);
        checkoutActingAsOwnerOf($clinic);

        $this->getJson('/api/v1/billing/subscription')
            ->assertOk()
            ->assertJsonPath('data.payments', [
                ['paid_at' => now()->subMonth()->toISOString(), 'amount_cents' => 24700, 'method' => 'card', 'receipt_url' => 'https://app.abacatepay.com/receipt/rcpt_0001', 'reversal' => null],
                ['paid_at' => now()->subMonths(2)->toISOString(), 'amount_cents' => 14700, 'method' => 'card', 'receipt_url' => null, 'reversal' => 'refund'],
                ['paid_at' => now()->subMonths(3)->toISOString(), 'amount_cents' => 24700, 'method' => 'card', 'receipt_url' => null, 'reversal' => 'chargeback'],
            ]);
    });

    it('só mostra o cancelamento no fim do período quando ele veio até o fim do período pago', function (string $canceledAt, bool $atPeriodEnd, string $status): void {
        $clinic = Clinic::factory()->create();
        checkoutGatewaySubscription($clinic, ['current_period_end' => now()->subDays(3), 'canceled_at' => Carbon::parse($canceledAt, 'UTC')]);
        checkoutActingAsOwnerOf($clinic);

        $this->getJson('/api/v1/billing/subscription')
            ->assertOk()
            ->assertJsonPath('data.cancel_at_period_end', $atPeriodEnd)
            ->assertJsonPath('data.status', $status);
    })->with([
        'antes do fim' => ['2026-10-09 12:00:00', true, 'canceled'],
        'no instante do fim' => ['2026-10-10 12:00:00', true, 'canceled'],
        'depois do fim, pelo gateway que desistiu da cobrança' => ['2026-10-10 12:00:01', false, 'past_due'],
    ]);

    it('mostra a assinatura paga com cancelamento agendado ainda ativa e com o checkout de reativação pendente', function (): void {
        $clinic = Clinic::factory()->create();
        checkoutGatewaySubscription($clinic, ['plan' => PlanCode::Essencial, 'canceled_at' => now()->subDay(), 'current_period_end' => now()->addDays(20)]);
        checkoutPendingFor($clinic, 'luxclin-profissional-mensal-v2');
        checkoutActingAsOwnerOf($clinic);

        $this->getJson('/api/v1/billing/subscription')
            ->assertOk()
            ->assertExactJson(['data' => [
                'plan' => 'essencial',
                'interval' => 'monthly',
                'status' => 'active',
                'current_period_end' => now()->addDays(20)->toISOString(),
                'cancel_at_period_end' => true,
                'scheduled_change' => null,
                'payments' => [],
                'pending_checkout' => [
                    'checkout_url' => CHECKOUT_PENDING_URL,
                    'plan' => 'profissional',
                    'interval' => 'monthly',
                    'created_at' => CHECKOUT_NOW,
                ],
            ]]);
    });
});

describe('verificação do pagamento', function (): void {
    it('confere no gateway o checkout pendente e devolve o mesmo corpo da situação da assinatura', function (array $gatewayCheckout, string $status, bool $pending, int $payments): void {
        $clinic = Clinic::factory()->trial()->create();
        $checkout = checkoutPendingFor($clinic, 'luxclin-profissional-mensal-v2');
        $this->gateway->withSubscriptionCheckout($checkout->gateway_checkout_id, [
            'customerId' => $checkout->gateway_customer_id,
            'items' => [['id' => $this->products['luxclin-profissional-mensal-v2'], 'quantity' => 1]],
            'amount' => $checkout->amount_cents,
            'paidAmount' => $checkout->amount_cents,
            ...$gatewayCheckout,
        ]);
        $this->gateway->withSubscription($checkout->gateway_checkout_id, 'subs_daVerificacao00000000000', ['customerId' => $checkout->gateway_customer_id, 'amount' => $checkout->amount_cents]);
        checkoutActingAsOwnerOf($clinic);

        $verified = $this->postJson('/api/v1/billing/checkout/verify')->assertOk();

        expect($verified->json('data.status'))->toBe($status)
            ->and($verified->json('data.pending_checkout') !== null)->toBe($pending)
            ->and($verified->json('data.payments'))->toHaveCount($payments)
            ->and($verified->json())->toBe($this->getJson('/api/v1/billing/subscription')->assertOk()->json());
    })->with([
        'pago no gateway' => [[], 'active', false, 1],
        'ainda pendente no gateway' => [['status' => 'PENDING', 'paidAmount' => null], 'trial', true, 0],
    ]);

    it('responde 503 com o gateway fora e mantém o checkout pendente', function (): void {
        $clinic = Clinic::factory()->trial()->create();
        $checkout = checkoutPendingFor($clinic, 'luxclin-profissional-mensal-v2');
        $this->gateway->failWith(500);
        checkoutActingAsOwnerOf($clinic);

        $this->postJson('/api/v1/billing/checkout/verify')
            ->assertStatus(503)
            ->assertJsonPath('code', 'SERVICE_UNAVAILABLE');

        expect($checkout->fresh()->status->value)->toBe('pending');
    });

    it('devolve data null sem consultar o gateway quando a clínica não tem checkout pendente nem assinatura, ignorando o corpo', function (): void {
        $other = Clinic::factory()->trial()->create();
        checkoutPendingFor($other, 'luxclin-profissional-mensal-v2');
        checkoutActingAsOwnerOf(Clinic::factory()->trial()->create());

        $this->postJson('/api/v1/billing/checkout/verify', ['checkout_id' => 'bill_pendente0000000000000001'])
            ->assertOk()
            ->assertExactJson(['data' => null]);

        expect(FakeAbacatePay::calls())->toBe([]);
    });

    it('recusa a quarta verificação no mesmo minuto com 429 e Retry-After', function (): void {
        checkoutActingAsOwnerOf(Clinic::factory()->trial()->create());

        foreach (range(1, 3) as $_) {
            $this->postJson('/api/v1/billing/checkout/verify')->assertOk();
        }

        $this->postJson('/api/v1/billing/checkout/verify')
            ->assertStatus(429)
            ->assertJsonPath('code', 'TOO_MANY_REQUESTS')
            ->assertHeader('Retry-After');
    });
});

it('ativa o premium da clínica em teste que paga o checkout e abre a ela os três módulos pagos', function (): void {
    config(['billing.enforce_modules' => true]);
    $clinic = Clinic::factory()->trial()->create();
    $owner = checkoutActingAsOwnerOf($clinic);

    $this->postJson('/api/v1/billing/checkout', ['plan' => 'premium', 'interval' => 'monthly'])->assertCreated();

    $checkout = BillingCheckout::query()->withoutGlobalScopes()->where('clinic_id', $clinic->id)->sole();
    expect($checkout->amount_cents)->toBe(49700);
    $this->gateway->withSubscriptionCheckout($checkout->gateway_checkout_id, [
        'customerId' => $checkout->gateway_customer_id,
        'items' => [['id' => $this->products['luxclin-premium-mensal-v1'], 'quantity' => 1]],
        'amount' => 49700,
        'paidAmount' => 49700,
    ]);
    $this->gateway->withSubscription($checkout->gateway_checkout_id, 'subs_premium00000000000000000', ['customerId' => $checkout->gateway_customer_id, 'amount' => 49700]);

    $this->postJson('/api/v1/billing/checkout/verify')
        ->assertOk()
        ->assertJsonPath('data.plan', 'premium')
        ->assertJsonPath('data.status', 'active');

    Passport::actingAs($owner->fresh());

    $this->getJson('/api/v1/analytics/age-bands')->assertOk();
});

describe('CNPJ da clínica com assinatura', function (): void {
    it('decide a troca do CNPJ nas configurações pela origem da assinatura', function (array $subscription, Closure $document, int $status): void {
        $clinic = Clinic::factory()->create(['document' => '11222333000181']);
        ClinicSubscription::factory()->create(['clinic_id' => $clinic->id, ...$subscription]);
        checkoutActingAsOwnerOf($clinic);

        $response = $this->putJson('/api/v1/clinic/settings', ['document' => $document(), 'business_hours' => WeeklyScheduleFixtures::grid()])->assertStatus($status);

        if ($status === 422) {
            $response->assertJsonPath('details.document', ['O CNPJ não pode ser trocado enquanto a clínica tem assinatura paga. Fale com o suporte para trocá-lo.']);
            expect($clinic->fresh()->document)->toBe('11222333000181');
        }
    })->with([
        'paga e ativa, CNPJ novo' => [['source' => 'gateway', 'gateway_subscription_id' => 'subs_ativa'], fn () => fake()->cnpj(), 422],
        'paga com cancelamento agendado, CNPJ novo' => [['source' => 'gateway', 'gateway_subscription_id' => 'subs_cancelada', 'canceled_at' => now()], fn () => fake()->cnpj(), 422],
        'paga e ativa, o mesmo CNPJ com máscara' => [['source' => 'gateway', 'gateway_subscription_id' => 'subs_mesma'], fn () => '11.222.333/0001-81', 200],
        'manual, CNPJ novo' => [[], fn () => fake()->cnpj(), 200],
    ]);
});

it('não reporta o checkout que espera o de outra aba e reporta as demais indisponibilidades do gateway', function (PaymentGatewayUnavailableException $exception, bool $reported): void {
    expect(app(ExceptionHandler::class)->shouldReport($exception))->toBe($reported);
})->with([
    'checkout em andamento' => [fn () => PaymentGatewayUnavailableException::checkoutInProgress('clinica'), false],
    'gateway sem resposta' => [fn () => PaymentGatewayUnavailableException::unreachable('/subscriptions/create'), true],
    'gateway respondeu erro' => [fn () => PaymentGatewayUnavailableException::respondedWith(500, '/subscriptions/create', 'Internal server error'), true],
    'preço sem produto no gateway' => [fn () => PaymentGatewayUnavailableException::productNotSynced('luxclin-profissional-mensal-v2'), true],
]);
