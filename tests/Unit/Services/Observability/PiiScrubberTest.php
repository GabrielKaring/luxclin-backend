<?php

declare(strict_types=1);

use App\Enums\WebhookSignatureVerdict;
use App\Enums\Weekday;
use App\Models\User;
use App\Services\Observability\PiiScrubber;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Contracts\Support\Jsonable;
use Illuminate\Support\Collection;

describe('reduce() por tipo de objeto', function (): void {
    it('reduz um BackedEnum ao value', function (): void {
        expect(PiiScrubber::value('dia', Weekday::Monday))->toBe(1);
    });

    it('reduz um UnitEnum puro ao name', function (): void {
        expect(PiiScrubber::value('verdict', WebhookSignatureVerdict::Valid))->toBe('Valid');
    });

    it('reduz um DateTimeInterface ao formato ATOM', function (): void {
        $moment = CarbonImmutable::parse('2026-09-11T10:00:00+00:00');

        expect(PiiScrubber::value('quando', $moment))->toBe('2026-09-11T10:00:00+00:00');
    });

    it('reduz um Arrayable filtrando as chaves sensíveis do array resultante', function (): void {
        $collection = new Collection(['email' => 'a@x.com', 'ok' => 1]);

        expect(PiiScrubber::value('lista', $collection))->toBe(['email' => '[filtrado]', 'ok' => 1]);
    });

    it('reduz um Model, que é Arrayable, filtrando os atributos sensíveis', function (): void {
        $user = new User(['name' => 'Ana Paula', 'email' => 'ana@exemplo.com']);

        $reduced = PiiScrubber::value('user', $user);

        expect($reduced['name'])->toBe('[filtrado]')
            ->and($reduced['email'])->toBe('[filtrado]');
    });

    it('reduz um JsonSerializable filtrando o array retornado por jsonSerialize', function (): void {
        $value = new class implements JsonSerializable
        {
            public function jsonSerialize(): mixed
            {
                return ['email' => 'js@x.com'];
            }
        };

        expect(PiiScrubber::value('obj', $value))->toBe(['email' => '[filtrado]']);
    });

    it('reduz um Jsonable decodificando o json e filtrando as chaves sensíveis', function (): void {
        $value = new class implements Jsonable
        {
            public function toJson($options = 0): string
            {
                return json_encode(['email' => 'jn@x.com']);
            }
        };

        expect(PiiScrubber::value('obj', $value))->toBe(['email' => '[filtrado]']);
    });

    it('reduz um Stringable ao texto filtrado', function (): void {
        $value = new class implements Stringable
        {
            public function __toString(): string
            {
                return 'contato jose@x.com';
            }
        };

        expect(PiiScrubber::value('obj', $value))->toBe('contato [filtrado]');
    });

    it('reduz um stdClass ao array filtrado', function (): void {
        $value = new stdClass;
        $value->email = 'std@x.com';

        expect(PiiScrubber::value('obj', $value))->toBe(['email' => '[filtrado]']);
    });

    it('redige por inteiro um objeto sem nenhuma das interfaces reconhecidas', function (): void {
        $value = new ArrayObject(['email' => 'ao@x.com']);

        expect(PiiScrubber::value('obj', $value))->toBe(PiiScrubber::REDACTED);
    });

    it('redige sem propagar quando o toArray() de um Arrayable lança', function (): void {
        $value = new class implements Arrayable
        {
            public function toArray(): array
            {
                throw new RuntimeException('boom');
            }
        };

        expect(PiiScrubber::value('obj', $value))->toBe(PiiScrubber::REDACTED);
    });

    it('redige sem propagar quando o jsonSerialize() de um JsonSerializable lança', function (): void {
        $value = new class implements JsonSerializable
        {
            public function jsonSerialize(): mixed
            {
                throw new RuntimeException('boom');
            }
        };

        expect(PiiScrubber::value('obj', $value))->toBe(PiiScrubber::REDACTED);
    });
});

describe('teto de profundidade e de orçamento de nós', function (): void {
    it('redige o nó que ultrapassa o MAX_DEPTH de 32 níveis de aninhamento', function (): void {
        $deep = 'folha';

        for ($i = 0; $i < 40; $i++) {
            $deep = ['nivel' => $deep];
        }

        $scrubbed = json_encode(PiiScrubber::values(['raiz' => $deep]));

        expect($scrubbed)
            ->toContain(PiiScrubber::REDACTED)
            ->not->toContain('folha');
    });

    it('redige os nós que ultrapassam o orçamento de MAX_NODES de 5000', function (): void {
        $wide = [];

        for ($i = 0; $i < 6000; $i++) {
            $wide["k{$i}"] = "v{$i}";
        }

        $scrubbed = PiiScrubber::values($wide);
        $redacted = array_filter($scrubbed, fn (mixed $v): bool => $v === PiiScrubber::REDACTED);

        expect($redacted)->toHaveCount(1000);
    });
});

final class PiiScrubberCycleNode implements Arrayable
{
    /** @var array<string, self> */
    public array $children = [];

    public function __construct(public string $label) {}

    public function toArray(): array
    {
        return ['label' => $this->label, 'children' => $this->children];
    }
}

describe('corte de ciclo e reuso legítimo em ramos irmãos', function (): void {
    it('corta o ciclo quando um objeto A referencia B que referencia A de volta', function (): void {
        $a = new PiiScrubberCycleNode('A');
        $b = new PiiScrubberCycleNode('B');
        $a->children = ['b' => $b];
        $b->children = ['a' => $a];

        $scrubbed = PiiScrubber::values(['raiz' => $a]);

        expect($scrubbed['raiz']['children']['b']['children']['a'])->toBe(PiiScrubber::REDACTED);
    });

    it('serializa o mesmo objeto por inteiro nos dois ramos quando ele aparece em ramos irmãos', function (): void {
        $shared = new PiiScrubberCycleNode('Shared');

        $scrubbed = PiiScrubber::values(['left' => $shared, 'right' => $shared]);

        expect($scrubbed['left'])->toBe(['label' => 'Shared', 'children' => []])
            ->and($scrubbed['right'])->toBe(['label' => 'Shared', 'children' => []]);
    });

    it('não herda orçamento nem caminho de uma varredura que a chamou de dentro de um toArray()', function (): void {
        $value = new class implements Arrayable
        {
            public function toArray(): array
            {
                return ['inner' => PiiScrubber::text('chamada aninhada jose@x.com')];
            }
        };

        expect(PiiScrubber::value('n', $value))->toBe(['inner' => 'chamada aninhada [filtrado]']);
    });
});

describe('describeThrowables', function (): void {
    it('troca a mensagem pela descrição completa e recursiva da cadeia previous quando descreve', function (): void {
        $inner = new RuntimeException('causa raiz');
        $outer = new RuntimeException('erro externo jose@x.com', 0, $inner);

        $scrubbed = PiiScrubber::values(['exception' => $outer], describeThrowables: true);

        expect($scrubbed['exception'])
            ->toHaveKeys(['class', 'message', 'origin', 'trace', 'previous'])
            ->and($scrubbed['exception']['class'])->toBe(RuntimeException::class)
            ->and($scrubbed['exception']['message'])->toBe('erro externo [filtrado]')
            ->and($scrubbed['exception']['previous']['message'])->toBe('causa raiz');
    });

    it('mantém só a mensagem filtrada, sem chave previous nem trace, quando não descreve', function (): void {
        $outer = new RuntimeException('erro externo jose@x.com', 0, new RuntimeException('causa raiz'));

        $scrubbed = PiiScrubber::values(['exception' => $outer]);

        expect($scrubbed['exception'])->toBe('erro externo [filtrado]');
    });
});

describe('text() nas linhas de diagnóstico do Postgres', function (): void {
    it('redige a linha CONTEXT preservando o rótulo', function (): void {
        expect(PiiScrubber::text('CONTEXT: SQL statement "INSERT INTO users (email) VALUES (paciente@exemplo.com)"'))
            ->toBe('CONTEXT: [filtrado]');
    });

    it('redige a linha HINT preservando o rótulo', function (): void {
        expect(PiiScrubber::text('HINT: verifique o e-mail paciente@exemplo.com'))
            ->toBe('HINT: [filtrado]');
    });

    it('devolve null para nullableText(null) sem chamar text()', function (): void {
        expect(PiiScrubber::nullableText(null))->toBeNull();
    });
});

describe('text() preserva identificador Classe::método apesar do :: hexadecimal', function (): void {
    it('não redige o identificador', function (string $identifier): void {
        expect(PiiScrubber::text($identifier))->toBe($identifier);
    })->with([
        'Carbon::now' => ['Carbon::now'],
        'model estático com create' => ['App\\Models\\User::create'],
        'self::CONST' => ['self::REDACTED'],
        'case de enum' => ['AppointmentStatus::Scheduled'],
        'DB::table' => ['DB::table'],
        'Cache::add' => ['Cache::add'],
        'DB::CAFE, sufixo hex sem dois pontos internos' => ['DB::CAFE'],
    ]);
});

describe('text() redige endereço IPv6 comprimido com mais de um grupo à direita', function (): void {
    it('redige o endereço inteiro', function (string $ip): void {
        expect(PiiScrubber::text("cliente {$ip} conectou"))->toBe('cliente [filtrado] conectou');
    })->with([
        'fe80::1234:5678' => ['fe80::1234:5678'],
        'fd00::abcd:1234' => ['fd00::abcd:1234'],
        'ff02::1:2' => ['ff02::1:2'],
        'fe80::a:b:c:d' => ['fe80::a:b:c:d'],
    ]);

    it('redige o endereço colado a um identificador vizinho, preservando o identificador', function (): void {
        expect(PiiScrubber::text('hostfe80::1 respondeu'))->toBe('host[filtrado] respondeu');
    });
});

describe('text() redige e-mail com acento no local part, no domínio e em Latin-1', function (): void {
    it('redige o e-mail inteiro', function (string $email): void {
        expect(PiiScrubber::text("contato: {$email}"))->toBe('contato: [filtrado]');
    })->with([
        'acento no fim do local part' => ['andré@x.com'],
        'acento no meio do local part' => ['josé.antonio@exemplo.com'],
        'acento no domínio' => ['a@josé.com.br'],
    ]);

    it('redige só o e-mail sem devolver a linha toda redigida quando a string tem bytes Latin-1 inválidos em UTF-8', function (): void {
        $latin1 = mb_convert_encoding('André diz: oi jose@x.com', 'ISO-8859-1', 'UTF-8');

        $scrubbed = PiiScrubber::text($latin1);

        expect($scrubbed)
            ->toContain('Andr')
            ->toContain('diz: oi [filtrado]')
            ->not->toBe(PiiScrubber::REDACTED);
    });
});

describe('orçamento da varredura de IP (IpRedactor::SCAN_BUDGET)', function (): void {
    it('não debita orçamento de uma corrida hexadecimal sem dois-pontos nem quadra pontilhada', function (): void {
        $hexSemDoisPontos = str_repeat('a1b2c3d4', 400);

        expect(PiiScrubber::text($hexSemDoisPontos))->toBe($hexSemDoisPontos);
    });

    it('não redige de forma espúria um corpo json com uuid, data iso e valor monetário', function (): void {
        $json = json_encode([
            'id' => 'f47ac10b-58cc-4372-a567-0e02b2c3d479',
            'created_at' => '2026-09-11T10:00:00Z',
            'total' => 1999.90,
        ]);

        expect(PiiScrubber::text($json))->toBe($json);
    });

    it('esgota o orçamento dentro de uma única string fragmentada em muitas corridas curtas com dois-pontos', function (): void {
        $fragmented = str_repeat('a:b ', 700);

        expect(PiiScrubber::text($fragmented))->toContain(PiiScrubber::REDACTED);
    });

    it('reinicia o orçamento a cada chamada de text(), sem herdar o esgotamento da chamada anterior', function (): void {
        $exhausting = str_repeat('a1:', 1000);

        PiiScrubber::text($exhausting);

        expect(PiiScrubber::text('short:run'))->toBe('short:run');
    });

    it('mantém barata e redigida uma corrida hexadecimal de 200 KB', function (): void {
        $big = str_repeat('abcd:ef01:', 20000);

        $start = microtime(true);
        $scrubbed = PiiScrubber::text($big);
        $elapsed = microtime(true) - $start;

        expect($scrubbed)->toBe(PiiScrubber::REDACTED)
            ->and($elapsed)->toBeLessThan(1.0);
    });
});

describe('urlPart()', function (): void {
    it('filtra pii do path preservando a query string sem pii', function (): void {
        expect(PiiScrubber::urlPart('/api/v1/clients/jose@x.com/photo'))
            ->toBe('/api/v1/clients/[filtrado]/photo');
    });

    it('filtra o path e a query string quando os dois têm pii', function (): void {
        expect(PiiScrubber::urlPart('/api/v1/clients?email=jose@x.com'))
            ->toBe('/api/v1/clients?email=%5Bfiltrado%5D');
    });

    it('preserva um path sem pii, com uuid, data e id numérico curto', function (): void {
        $path = '/api/v1/clients/f47ac10b-58cc-4372-a567-0e02b2c3d479/appointments/42?date=2026-09-11';

        expect(PiiScrubber::urlPart($path))->toBe($path);
    });

    it('passa uma query string nua sem path pelo parse_str, preservando chave inocente', function (): void {
        expect(PiiScrubber::urlPart('status[]=a&status[]=b&flag'))
            ->toBe('status[]=a&status[]=b&flag');
    });
});

describe('scrubValues() e chave de array', function (): void {
    it('filtra pelo valor de uma chave que é e-mail e pelo conteúdo de uma chave cpf numérica de 11 dígitos', function (): void {
        $scrubbed = PiiScrubber::values([
            'jose@x.com' => 'valor-de-uma-chave-email',
            12345678910 => 'onze-digitos-vira-chave-cpf',
            'inocente' => 'ok',
        ]);

        expect($scrubbed)->toHaveKey('inocente')
            ->and($scrubbed['inocente'])->toBe('ok')
            ->and(array_key_exists('jose@x.com', $scrubbed))->toBeFalse()
            ->and(array_key_exists(12345678910, $scrubbed))->toBeFalse();

        $filteredKeys = array_filter(array_keys($scrubbed), fn (int|string $k): bool => str_starts_with((string) $k, PiiScrubber::REDACTED));

        expect($filteredKeys)->toHaveCount(2);
    });

    it('preserva tipo e ordem de uma chave inocente e resolve a colisão de duas chaves sensíveis com o sufixo -2', function (): void {
        $scrubbed = PiiScrubber::values([
            'jose@x.com' => 'v1',
            'maria@x.com' => 'v2',
        ]);

        expect($scrubbed)->toBe([
            PiiScrubber::REDACTED => 'v1',
            PiiScrubber::REDACTED.'-2' => 'v2',
        ]);
    });

    it('mantém a lista como lista, sem reindexar nem virar objeto, depois de filtrar', function (): void {
        $scrubbed = PiiScrubber::values(['a@x.com', 'b@y.com', 'plain']);

        expect(array_is_list($scrubbed))->toBeTrue()
            ->and($scrubbed)->toBe(['[filtrado]', '[filtrado]', 'plain'])
            ->and(json_encode($scrubbed))->toBe('["[filtrado]","[filtrado]","plain"]');
    });
});
