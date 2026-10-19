<?php

declare(strict_types=1);

use App\Enums\BounceClassification;
use App\Models\Clinic;
use App\Models\UndeliverableAddress;
use App\Models\User;
use App\Notifications\PasswordChangedNotification;
use App\Repositories\Contracts\UndeliverableAddressRepositoryInterface;
use App\Repositories\Eloquent\UndeliverableAddressRepository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\LogRecord;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

const WEBHOOK_KEY = 'chave-do-webhook-de-teste';

beforeEach(function (): void {
    config(['services.resend.webhook_secret' => 'whsec_'.base64_encode(WEBHOOK_KEY)]);
});

function signedHeaders(string $eventId, string $payload, ?int $timestamp = null, ?string $key = null): array
{
    $timestamp ??= now()->getTimestamp();
    $digest = base64_encode(hash_hmac('sha256', $eventId.'.'.$timestamp.'.'.$payload, $key ?? WEBHOOK_KEY, true));

    return [
        'HTTP_SVIX_ID' => $eventId,
        'HTTP_SVIX_TIMESTAMP' => (string) $timestamp,
        'HTTP_SVIX_SIGNATURE' => 'v1,'.$digest,
    ];
}

function deliverWebhook(string $payload, array $headers): TestResponse
{
    return test()->call('POST', '/api/webhooks/resend', [], [], [], array_merge([
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
    ], $headers), $payload);
}

function bounceEvent(mixed $to, ?string $bounceType = 'Permanent', string $type = 'email.bounced'): string
{
    $data = ['email_id' => '56761188-7520-42d8-8898-ff6fc54ce618', 'to' => $to];

    if ($bounceType !== null) {
        $data['bounce'] = ['type' => $bounceType];
    }

    return json_encode(['type' => $type, 'created_at' => '2026-10-08T12:00:00.000Z', 'data' => $data]);
}

function captureWebhookLog(): TestHandler
{
    config([
        'logging.default' => 'capture',
        'logging.channels.capture' => ['driver' => 'monolog', 'handler' => TestHandler::class],
    ]);

    Log::forgetChannel('capture');

    /** @var TestHandler $handler */
    $handler = Log::channel('capture')->getLogger()->getHandlers()[0];

    return $handler;
}

it('processa o evento assinado e devolve recebido', function (): void {
    $payload = bounceEvent(['Devolvida@Clinica.com']);

    $response = deliverWebhook($payload, signedHeaders('msg_2b1c8f9e4a', $payload));

    $response->assertOk()->assertExactJson(['received' => true]);

    $registro = UndeliverableAddress::query()->sole();

    expect($registro->address)->toBe('devolvida@clinica.com')
        ->and($registro->classification->value)->toBe('permanent')
        ->and($registro->blocked_until)->toBeNull();
});

it('recusa com 401 e sem gravar nada tudo o que a assinatura não cobre', function (): void {
    $payload = bounceEvent(['devolvida@clinica.com']);
    $assinado = signedHeaders('msg_2b1c8f9e4a', $payload);

    $recusas = [
        'corpo alterado depois de assinado' => [str_replace('devolvida', 'devolvidb', $payload), $assinado],
        'espaço em branco inserido depois de assinado' => [substr_replace($payload, ' ', 1, 0), $assinado],
        'cabeçalhos ausentes' => [$payload, []],
        'carimbo de tempo fora da janela' => [
            $payload,
            signedHeaders('msg_2b1c8f9e4a', $payload, now()->getTimestamp() - 301),
        ],
        'carimbo de tempo que não é número' => [
            $payload,
            array_merge($assinado, ['HTTP_SVIX_TIMESTAMP' => 'ontem']),
        ],
    ];

    foreach ($recusas as $motivo => [$corpo, $cabecalhos]) {
        expect(deliverWebhook($corpo, $cabecalhos)->assertStatus(401)->json())
            ->toBe([
                'error' => true,
                'code' => 'INVALID_SIGNATURE',
                'message' => 'Assinatura do webhook inválida.',
            ], $motivo);
    }

    expect(UndeliverableAddress::query()->count())->toBe(0);
});

it('distingue no log o segredo não configurado da assinatura inválida', function (): void {
    $payload = bounceEvent(['devolvida@clinica.com']);
    $handler = captureWebhookLog();

    config(['services.resend.webhook_secret' => null]);
    deliverWebhook($payload, signedHeaders('msg_sem_segredo', $payload))->assertStatus(401);

    $erro = collect($handler->getRecords())->first(fn (LogRecord $r): bool => $r->level === Level::Error);

    expect($erro)->not->toBeNull()
        ->and($erro->message)->toContain('segredo do provedor não configurado')
        ->and($erro->context['event_id'])->toBe('msg_sem_segredo')
        ->and(json_encode($erro->context))->not->toContain('whsec_');

    config(['services.resend.webhook_secret' => 'whsec_'.base64_encode(WEBHOOK_KEY)]);
    deliverWebhook($payload, array_merge(
        signedHeaders('msg_forjado', $payload),
        ['HTTP_SVIX_SIGNATURE' => 'v1,YXNzaW5hdHVyYS1pbnZhbGlkYQ=='],
    ))->assertStatus(401);

    $aviso = collect($handler->getRecords())->first(fn (LogRecord $r): bool => $r->level === Level::Warning);

    expect($aviso)->not->toBeNull()
        ->and($aviso->message)->toContain('assinatura inválida')
        ->and($aviso->context['event_id'])->toBe('msg_forjado');
});

it('recusa com 401 e loga como erro, sem gravar nada, o segredo malformado no ambiente', function (): void {
    $payload = bounceEvent(['devolvida@clinica.com']);
    $handler = captureWebhookLog();

    $segredoMalformado = base64_encode(WEBHOOK_KEY);
    config(['services.resend.webhook_secret' => $segredoMalformado]);

    $response = deliverWebhook($payload, signedHeaders('msg_segredo_malformado', $payload, key: WEBHOOK_KEY));

    $response->assertStatus(401)->assertExactJson([
        'error' => true,
        'code' => 'INVALID_SIGNATURE',
        'message' => 'Assinatura do webhook inválida.',
    ]);

    expect(UndeliverableAddress::query()->count())->toBe(0);

    $erro = collect($handler->getRecords())->first(fn (LogRecord $r): bool => $r->level === Level::Error);

    expect($erro)->not->toBeNull()
        ->and($erro->message)->toContain('segredo do provedor malformado')
        ->and($erro->context['event_id'])->toBe('msg_segredo_malformado')
        ->and(json_encode($erro->context))->not->toContain($segredoMalformado)
        ->and(collect($handler->getRecords())->contains(fn (LogRecord $r): bool => $r->level === Level::Warning))->toBeFalse();
});

it('recusa com 422 no envelope padrão o corpo que não pode ser um evento', function (): void {
    $corpos = [
        'objeto sem tipo' => json_encode(['data' => ['to' => ['devolvida@clinica.com']]]),
        'corpo que não é objeto' => '"email.bounced"',
    ];

    foreach ($corpos as $motivo => $corpo) {
        expect(deliverWebhook($corpo, signedHeaders('msg_'.md5($corpo), $corpo))->assertStatus(422)->json())
            ->toBe([
                'error' => true,
                'code' => 'VALIDATION_ERROR',
                'message' => 'Os dados fornecidos são inválidos.',
                'details' => ['type' => ['O campo type é obrigatório.']],
            ], $motivo);
    }

    expect(UndeliverableAddress::query()->count())->toBe(0);
});

it('classifica o bloqueio pelo tipo do evento e ignora o que não é de entregabilidade', function (): void {
    $this->freezeTime();

    $prazo = now()->addHours(72);

    $eventos = [
        'permanente@clinica.com' => [bounceEvent(['permanente@clinica.com'], 'Permanent'), 'permanent', null],
        'cheia@clinica.com' => [bounceEvent(['cheia@clinica.com'], 'Transient'), 'transient', $prazo],
        'sem-tipo@clinica.com' => [bounceEvent(['sem-tipo@clinica.com'], null), 'undetermined', $prazo],
        'spam@clinica.com' => [bounceEvent(['spam@clinica.com'], null, 'email.complained'), 'permanent', null],
        'entregue@clinica.com' => [bounceEvent(['entregue@clinica.com'], null, 'email.delivered'), null, null],
    ];

    foreach ($eventos as $endereco => [$payload, $classificacao, $prazoEsperado]) {
        deliverWebhook($payload, signedHeaders('msg_'.$endereco, $payload))
            ->assertOk()
            ->assertExactJson(['received' => true]);

        $registro = UndeliverableAddress::query()->where('address', $endereco)->first();

        if ($classificacao === null) {
            expect($registro)->toBeNull($endereco);

            continue;
        }

        expect($registro)->not->toBeNull($endereco)
            ->and($registro->classification->value)->toBe($classificacao, $endereco)
            ->and($registro->blocked_until?->toIso8601String())->toBe($prazoEsperado?->toIso8601String(), $endereco);
    }
});

it('mantém o bloqueio mais forte quando o evento seguinte é mais fraco', function (): void {
    UndeliverableAddress::factory()->create(['address' => 'spam@clinica.com']);
    UndeliverableAddress::factory()->transient(200)->create(['address' => 'cheia@clinica.com']);

    $prazoLongo = UndeliverableAddress::query()->where('address', 'cheia@clinica.com')->value('blocked_until');

    $payload = bounceEvent(['spam@clinica.com', 'cheia@clinica.com'], 'Transient');

    deliverWebhook($payload, signedHeaders('msg_transitorio', $payload))->assertOk();

    $permanente = UndeliverableAddress::query()->where('address', 'spam@clinica.com')->sole();
    $comPrazo = UndeliverableAddress::query()->where('address', 'cheia@clinica.com')->sole();

    expect($permanente->classification)->toBe(BounceClassification::Permanent)
        ->and($permanente->blocked_until)->toBeNull()
        ->and($comPrazo->classification)->toBe(BounceClassification::Transient)
        ->and($comPrazo->blocked_until)->toEqual($prazoLongo);
});

it('estende o prazo quando o evento seguinte bloqueia por mais tempo', function (): void {
    UndeliverableAddress::factory()->transient(1)->create(['address' => 'cheia@clinica.com']);

    $payload = bounceEvent(['cheia@clinica.com'], 'Transient');

    deliverWebhook($payload, signedHeaders('msg_estende', $payload))->assertOk();

    $registro = UndeliverableAddress::query()->where('address', 'cheia@clinica.com')->sole();

    expect($registro->blocked_until->greaterThan(now()->addHours(70)))->toBeTrue();
});

it('não repete o efeito quando o provedor reentrega o mesmo evento', function (): void {
    $payload = bounceEvent(['devolvida@clinica.com'], 'Permanent');

    deliverWebhook($payload, signedHeaders('msg_reentregue', $payload))->assertOk();

    $primeiroRegistro = UndeliverableAddress::query()->where('address', 'devolvida@clinica.com')->sole();

    $this->travel(5)->minutes();

    deliverWebhook($payload, signedHeaders('msg_reentregue', $payload))->assertOk();

    $depois = UndeliverableAddress::query()->where('address', 'devolvida@clinica.com')->sole();

    expect(UndeliverableAddress::query()->count())->toBe(1)
        ->and($depois->reported_at)->toEqual($primeiroRegistro->reported_at)
        ->and($depois->updated_at)->toEqual($primeiroRegistro->updated_at);
});

it('devolve a marca do evento quando a gravação falha, para a reentrega ter efeito', function (): void {
    app()->bind(UndeliverableAddressRepositoryInterface::class, fn (): UndeliverableAddressRepositoryInterface => new class implements UndeliverableAddressRepositoryInterface
    {
        public function blocking(string $address): ?UndeliverableAddress
        {
            return null;
        }

        public function find(string $address, bool $lock = false): ?UndeliverableAddress
        {
            return null;
        }

        public function record(string $address, BounceClassification $classification, ?Carbon $blockedUntil): UndeliverableAddress
        {
            throw new RuntimeException('banco indisponível');
        }
    });

    $payload = bounceEvent(['devolvida@clinica.com'], 'Permanent');

    deliverWebhook($payload, signedHeaders('msg_falhou', $payload))->assertStatus(500);

    expect(UndeliverableAddress::query()->count())->toBe(0);

    app()->bind(UndeliverableAddressRepositoryInterface::class, UndeliverableAddressRepository::class);

    deliverWebhook($payload, signedHeaders('msg_falhou', $payload))->assertOk();

    expect(UndeliverableAddress::query()->where('address', 'devolvida@clinica.com')->exists())->toBeTrue();
});

it('lê o destinatário nas quatro formas que o provedor manda e registra o descarte do ilegível', function (): void {
    $handler = captureWebhookLog();

    $formas = [
        'lista' => [['um@clinica.com'], ['um@clinica.com']],
        'string única' => ['dois@clinica.com', ['dois@clinica.com']],
        'com nome' => ['Maria Souza <tres@clinica.com>', ['tres@clinica.com']],
        'vários por vírgula' => [
            'quatro@clinica.com, cinco@clinica.com',
            ['quatro@clinica.com', 'cinco@clinica.com'],
        ],
        'vários com nome' => [
            'Ana Lima <seis@clinica.com>, Bia Melo <sete@clinica.com>',
            ['seis@clinica.com', 'sete@clinica.com'],
        ],
        'endereço puro combinado com nome' => [
            'oito@clinica.com, Ana Lima <nove@clinica.com>',
            ['oito@clinica.com', 'nove@clinica.com'],
        ],
        'ilegível' => [42, []],
        'sem arroba' => ['não-e-endereco', []],
        'lista com um item ilegível' => [['dez@clinica.com', 42], ['dez@clinica.com']],
    ];

    foreach ($formas as $forma => [$to, $esperados]) {
        $payload = bounceEvent($to, 'Permanent');

        deliverWebhook($payload, signedHeaders('msg_'.md5($payload), $payload))
            ->assertOk()
            ->assertExactJson(['received' => true]);

        foreach ($esperados as $endereco) {
            expect(UndeliverableAddress::query()->where('address', $endereco)->exists())->toBeTrue($forma);
        }
    }

    expect(UndeliverableAddress::query()->count())->toBe(10);

    $descartes = collect($handler->getRecords())
        ->filter(fn (LogRecord $r): bool => str_contains($r->message, 'Destinatário ilegível'));

    expect($descartes)->toHaveCount(3)
        ->and($descartes->pluck('context.type')->all())->toBe(['int', 'string', 'int'])
        ->and($descartes->last()->context['sample'])->toBeNull();
});

it('para de enfileirar e-mail para quem reclamou de spam', function (): void {
    $clinic = Clinic::factory()->create();
    app(PermissionRegistrar::class)->setPermissionsTeamId($clinic->id);

    $dono = User::factory()->create(['clinic_id' => $clinic->id, 'email' => 'spam@clinica.com']);

    $payload = bounceEvent(['spam@clinica.com'], null, 'email.complained');

    deliverWebhook($payload, signedHeaders('msg_reclamacao', $payload))->assertOk();

    Queue::fake();

    $dono->notify(new PasswordChangedNotification('spam@clinica.com'));

    Queue::assertNothingPushed();
});
