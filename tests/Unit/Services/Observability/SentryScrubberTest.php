<?php

declare(strict_types=1);

use App\Services\Observability\SentryScrubber;
use Sentry\Breadcrumb;
use Sentry\Event;
use Sentry\Frame;
use Sentry\Stacktrace;
use Sentry\Tracing\Span;
use Sentry\UserDataBag;

/**
 * @param  array<string, mixed>  $request
 * @return array<string, mixed>
 */
function scrubbedRequest(array $request): array
{
    return SentryScrubber::scrubEvent(Event::createEvent()->setRequest($request))->getRequest();
}

function scrubbedMessage(string $message): ?string
{
    return SentryScrubber::scrubEvent(Event::createEvent()->setMessage($message))->getMessage();
}

function looksLikeIpByRfcRule(string $value): bool
{
    if (filter_var($value, FILTER_VALIDATE_IP) === false) {
        return false;
    }

    if (! str_contains($value, ':')) {
        return true;
    }

    return preg_match('/\d/', $value) === 1 || substr_count($value, ':') > 2;
}

function assertNoIpAddressLeaks(string $output): void
{
    $length = strlen($output);

    for ($start = 0; $start < $length; $start++) {
        for ($size = 3; $size <= min(45, $length - $start); $size++) {
            expect(looksLikeIpByRfcRule(substr($output, $start, $size)))->toBeFalse();
        }
    }
}

/**
 * A palavra vizinha à corrida hexadecimal pode perder até 4 caracteres para o lado seguro do
 * filtro (é o `e` de `minute` e o `face` de `interface` sendo hex válido); além disso é vazamento.
 */
function assertNeighborSurvivesWithTolerance(string $neighbor, string $output, int $tolerance = 4): void
{
    $survivingLength = max(0, strlen($neighbor) - $tolerance);

    expect($output)->toContain(substr($neighbor, 0, $survivingLength));
}

it('filtra cpf, senha, e-mails, data de nascimento e telefone aninhado do corpo, preservando clinic_id', function (): void {
    $data = scrubbedRequest([
        'data' => [
            'cpf' => '123.456.789-10',
            'password' => 'segredo',
            'senhaAtual' => 'outro-segredo',
            'emails' => ['paciente@exemplo.com'],
            'birthdate' => '1990-05-20',
            'contato' => ['telefone' => '(11) 91234-5678'],
            'clinic_id' => 'a1b2c3',
        ],
    ])['data'];

    expect($data['cpf'])->toBe('[filtrado]')
        ->and($data['password'])->toBe('[filtrado]')
        ->and($data['senhaAtual'])->toBe('[filtrado]')
        ->and($data['emails'])->toBe('[filtrado]')
        ->and($data['birthdate'])->toBe('[filtrado]')
        ->and($data['contato']['telefone'])->toBe('[filtrado]')
        ->and($data['clinic_id'])->toBe('a1b2c3');
});

it('trata o corpo recebido como string conforme a decodificação', function (?string $body, mixed $expected): void {
    expect(scrubbedRequest(['data' => $body])['data'])->toBe($expected);
})->with([
    'json decodificável filtra pelas mesmas chaves' => [json_encode(['cpf' => '123.456.789-10', 'clinic_id' => 'a1b2c3']), ['cpf' => '[filtrado]', 'clinic_id' => 'a1b2c3']],
    'string não decodificável sai redigida por inteiro' => ['isto não é json, cpf 123.456.789-10', '[filtrado]'],
    'string vazia não é tocada' => ['', ''],
]);

it('filtra o cpf tanto na url quanto no query_string, preservando os demais campos do request', function (): void {
    $request = scrubbedRequest([
        'method' => 'GET',
        'url' => 'https://api.exemplo.com/api/v1/clients?search=123.456.789-10',
        'query_string' => 'search=123.456.789-10',
    ]);

    expect($request['method'])->toBe('GET')
        ->and($request['url'])->not->toContain('123.456.789-10')
        ->and($request['query_string'])->not->toContain('123.456.789-10');
});

it('mantém a query string byte a byte igual quando nenhuma chave é sensível', function (): void {
    $queryString = 'status[]=a&status[]=b&flag';

    $request = scrubbedRequest([
        'url' => "https://api.exemplo.com/api/v1/clients?{$queryString}",
        'query_string' => $queryString,
    ]);

    expect($request['query_string'])->toBe($queryString)
        ->and($request['url'])->toBe("https://api.exemplo.com/api/v1/clients?{$queryString}");
});

it('remove cookies e env do request e filtra os headers Authorization e X-Auth-Token, preservando Accept', function (): void {
    $request = scrubbedRequest([
        'cookies' => ['session' => 'abc'],
        'env' => ['REMOTE_ADDR' => '10.0.0.1'],
        'headers' => [
            'Authorization' => 'Bearer token-secreto',
            'X-Auth-Token' => 'token-secreto',
            'Accept' => 'application/json',
        ],
    ]);

    expect($request)->not->toHaveKeys(['cookies', 'env'])
        ->and($request['headers']['Authorization'])->toBe('[filtrado]')
        ->and($request['headers']['X-Auth-Token'])->toBe('[filtrado]')
        ->and($request['headers']['Accept'])->toBe('application/json');
});

it('não filtra a chave exception nem o header Accept apesar da colisão de prefixo com cep', function (): void {
    $data = scrubbedRequest([
        'data' => [
            'exception' => 'mensagem de diagnóstico',
            'cep' => '01234-567',
        ],
    ])['data'];

    expect($data['exception'])->toBe('mensagem de diagnóstico')
        ->and($data['cep'])->toBe('[filtrado]');
});

it('corta o sql interpolado de uma query exception sem linha de DETAIL, preservando o sqlstate', function (): void {
    $message = scrubbedMessage(
        'SQLSTATE[42601]: Syntax error: 7 ERROR:  syntax error at or near "FRON" (Connection: pgsql, SQL: select FRON users where email = paciente@exemplo.com)'
    );

    expect($message)
        ->toContain('SQLSTATE[42601]')
        ->not->toContain('paciente@exemplo.com')
        ->not->toContain('select FRON');
});

it('mantém intacto dado de diagnóstico que não é pii', function (string $text): void {
    expect(scrubbedMessage($text))->toBe($text);
})->with([
    'epoch de dez dígitos' => ['expires=1757462400'],
    'data e hora iso com timezone' => ['2026-09-10T10:30:00-03:00'],
    'versão de pacote' => ['laravel 12.56.0'],
    'endereço tcp de infraestrutura' => ['tcp://pgsql:5432'],
    'trace id de 32 hex' => ['4c1f9b2a3d4e5f607182930415263748'],
    'uuid' => ['f47ac10b-58cc-4372-a567-0e02b2c3d479'],
    'total com separador de milhar' => ['total 1.000.000.000'],
    'chave de cache com hora, sem ip' => ['laravel_database_cache:appointment:12:34:56'],
    'sqlstate com nome de constraint entre aspas' => ['SQLSTATE[23505]: duplicate key "clients_cpf_unique"'],
]);

it('redige ip em qualquer formato dentro de texto livre', function (string $ip): void {
    expect(scrubbedMessage("cliente {$ip} tentou login"))
        ->toBe('cliente [filtrado] tentou login');
})->with([
    'ipv4' => ['192.168.1.20'],
    'ipv6 comprimido' => ['2804:14d8::1'],
    'ipv4 mapeado em ipv6' => ['::ffff:200.150.100.50'],
]);

it('nunca deixa nenhum trecho da saída validar como ip, aceitando perder até 4 caracteres da palavra vizinha à corrida hexadecimal', function (string $text, string $neighbor): void {
    $scrubbed = scrubbedMessage($text);

    assertNoIpAddressLeaks($scrubbed);
    assertNeighborSurvivesWithTolerance($neighbor, $scrubbed);
})->with([
    'chave de teto terminada no ip' => [
        'portal-register:minute:2804:14d8:48a2:8500:1111:2222:3333:1',
        'portal-register:minute',
    ],
    'nome cujo sufixo hex se funde ao ip' => [
        'interface:2804:14d8:48a2:8500:1111:2222:3333:4444',
        'interface',
    ],
]);

it('não deixa mais o primeiro grupo do ipv6 exposto quando a corrida tem um sufixo extra de exatamente quatro hex', function (): void {
    $scrubbed = scrubbedMessage('2804:14d8:48a2:8500:1111:2222:3333:4444:abcd');

    assertNoIpAddressLeaks($scrubbed);
    expect($scrubbed)->toBe('[filtrado]');
});

it('redige o endereço inteiro em corridas hexadecimais compostas por prefixo de rede, mac, zona, colchete ou mais de um ip', function (string $text, string $expected): void {
    $scrubbed = scrubbedMessage($text);

    assertNoIpAddressLeaks($scrubbed);
    expect($scrubbed)->toBe($expected);
})->with([
    'endereço mac seguido de ipv6' => [
        '00:1a:2b:3c:4d:5e:2804:14d8:48a2:8500:1111:2222:3333:4444',
        '[filtrado]',
    ],
    'forma bracketada de porta redis' => [
        '[::1]:6379',
        '[[filtrado]]:6379',
    ],
    'dois endereços em corridas separadas por vírgula' => [
        'ip=10.0.0.1,10.0.0.2',
        'ip=[filtrado],[filtrado]',
    ],
]);

it('filtra a descrição e os dados de um span de cache com ip e a query de um span de http client', function (): void {
    $cacheSpan = new Span;
    $cacheSpan->setOp('cache.get');
    $cacheSpan->setDescription('login:ip:192.168.10.20');
    $cacheSpan->setData(['cache.key' => 'login:ip:192.168.10.20']);

    $httpSpan = new Span;
    $httpSpan->setOp('http.client');
    $httpSpan->setDescription('GET https://api.exemplo.com/v1/clients?email=paciente@exemplo.com');

    $event = Event::createTransaction()->setSpans([$cacheSpan, $httpSpan]);
    $scrubbed = SentryScrubber::scrubEvent($event)->getSpans();

    expect($scrubbed[0]->getDescription())->toBe('login:ip:[filtrado]')
        ->and($scrubbed[0]->getData())->toBe(['cache.key' => 'login:ip:[filtrado]'])
        ->and($scrubbed[1]->getDescription())->toBe('GET https://api.exemplo.com/v1/clients?email=[filtrado]');
});

it('reduz o usuário ao id e filtra contexto, tag e metadata de breadcrumb sensíveis', function (): void {
    $event = Event::createEvent()
        ->setUser(UserDataBag::createFromArray(['id' => 'u1', 'email' => 'paciente@exemplo.com']))
        ->setTags(['email_contato' => 'paciente@exemplo.com', 'route' => 'clients.show'])
        ->setContext('recipient', ['email' => 'paciente@exemplo.com']);

    $breadcrumb = new Breadcrumb(
        Breadcrumb::LEVEL_INFO,
        Breadcrumb::TYPE_DEFAULT,
        'mail',
        'enviado para paciente@exemplo.com',
        ['recipient' => 'paciente@exemplo.com', 'skin_observations' => 'acne leve'],
    );
    $event->setBreadcrumb([$breadcrumb]);

    $scrubbed = SentryScrubber::scrubEvent($event);

    expect($scrubbed->getUser()->getId())->toBe('u1')
        ->and($scrubbed->getUser()->getEmail())->toBeNull()
        ->and($scrubbed->getTags())->toBe(['email_contato' => '[filtrado]', 'route' => 'clients.show'])
        ->and($scrubbed->getContexts()['recipient'])->toBe(['email' => '[filtrado]']);

    $scrubbedBreadcrumb = $scrubbed->getBreadcrumbs()[0];

    expect($scrubbedBreadcrumb->getMessage())->toBe('enviado para [filtrado]')
        ->and($scrubbedBreadcrumb->getMetadata())->toBe(['recipient' => '[filtrado]', 'skin_observations' => '[filtrado]']);
});

it('filtra o e-mail e o cpf dos argumentos de um frame do stack trace anexado ao próprio evento, sem exceção', function (): void {
    $frame = new Frame('App\\Services\\Client\\ClientService::create', 'ClientService.php', 42, vars: [
        'email' => 'paciente.anexada@exemplo.com',
        'documento' => '123.456.789-09',
        'clinicId' => 7,
    ]);
    $event = Event::createEvent()->setMessage('cadastro lento')->setStacktrace(new Stacktrace([$frame]));

    $vars = SentryScrubber::scrubEvent($event)->getStacktrace()->getFrames()[0]->getVars();

    expect(json_encode($vars, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE))
        ->not->toContain('paciente.anexada@exemplo.com')
        ->not->toContain('123.456.789-09')
        ->not->toContain('"clinicId":7');
});
