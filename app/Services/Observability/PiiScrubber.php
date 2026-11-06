<?php

declare(strict_types=1);

namespace App\Services\Observability;

use BackedEnum;
use DateTimeInterface;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Contracts\Support\Jsonable;
use JsonSerializable;
use SplObjectStorage;
use stdClass;
use Stringable;
use Throwable;
use UnitEnum;

final class PiiScrubber
{
    public const REDACTED = '[filtrado]';

    private const SENSITIVE_KEYS = [
        'addr',
        'anamnese',
        'applied_product',
        'authorization',
        'bairro',
        'birth',
        'card',
        'celular',
        'cep',
        'cidade',
        'city',
        'cnpj',
        'complement',
        'complemento',
        'cookie',
        'cpf',
        'diagnostic',
        'district',
        'document',
        'email',
        'endereco',
        'filename',
        'gender',
        'guardian',
        'input',
        'ip',
        'logradouro',
        'name',
        'nascimento',
        'nome',
        'note',
        'observacao',
        'observation',
        'password',
        'phone',
        'prontuario',
        'reason',
        'recipient',
        'rua',
        'search',
        'secret',
        'senha',
        'signature',
        'skin_observation',
        'street',
        'telefone',
        'token',
        'username',
        'zip',
    ];

    private const MAX_DEPTH = 32;

    private const MAX_NODES = 5000;

    private const SQL_MARKER = ', SQL: ';

    private const DB_DETAIL_BLOCK = '/^(DETAIL|CONTEXT|HINT):.*/ims';

    private const CHAINED_EXCEPTION = "\n\nNext ";

    private const STACK_TRACE = "\nStack trace:\n";

    private const EXCEPTION_ORIGIN = '/^(.*) in ([^\n]+:\d+)$/s';

    private const TRACE_FRAME = '/^(#\d+ (?:[^\n]*?\(\d+\)|\[internal function\]): )(.+)$/s';

    private const TRACE_END = '/^#\d+ \{main\}$/';

    private const TEXT_PATTERNS = [
        '/[\w.+\-\x80-\xff]+@[\w\-\x80-\xff]+\.[\w.\-\x80-\xff]{2,}/i',
        '/\b\d{3}\.\d{3}\.\d{3}-\d{2}\b|\b\d{11}\b/',
        // CNPJ e telefone só com pontuação. A corrida de dígitos sem separador seria
        // indistinguível de epoch e de id numérico, e apagaria o dado de diagnóstico:
        // o `expires` da URL assinada da foto clínica é epoch de 10 dígitos. Sem
        // pontuação, quem cobre esses dois é a chave (`cnpj`, `document`, `phone`).
        '/\b\d{2}\.\d{3}\.\d{3}\/\d{4}-\d{2}\b/',
        '/(?:\+?55[\s-])?(?:\(\d{2}\)\s?|\b\d{2}[\s-])9?\d{4}[\s-]?\d{4}\b/',
    ];

    /**
     * Objetos no caminho atual, para cortar ciclo. Vale o caminho, não a varredura inteira: o
     * mesmo objeto em dois ramos irmãos é repetição legítima.
     */
    private SplObjectStorage $onPath;

    private int $depth = 0;

    private int $budget = self::MAX_NODES;

    /**
     * O estado de varredura é de instância e cada chamada de fora cria a sua, então varredura
     * aninhada — log escrito de dentro de um `toArray()` — não herda orçamento nem caminho.
     */
    private function __construct(private readonly bool $describeThrowables)
    {
        $this->onPath = new SplObjectStorage;
    }

    /**
     * Texto livre passa pelas três barreiras: o SQL interpolado pela `QueryException`, as
     * linhas de detalhe do Postgres e os padrões de e-mail, documento e endereço.
     */
    public static function text(string $value): string
    {
        $value = self::cutSqlBindings($value);
        $value = preg_replace(self::DB_DETAIL_BLOCK, '$1: '.self::REDACTED, $value) ?? self::REDACTED;
        $value = preg_replace(self::TEXT_PATTERNS, self::REDACTED, $value) ?? self::REDACTED;

        return IpRedactor::redact($value);
    }

    public static function exceptionReport(string $report): string
    {
        return implode(self::CHAINED_EXCEPTION, array_map(
            self::chainedException(...),
            explode(self::CHAINED_EXCEPTION, $report),
        ));
    }

    public static function throwableReport(Throwable $exception): string
    {
        $entries = [];

        for ($current = $exception; $current !== null; $current = $current->getPrevious()) {
            $message = $current->getMessage();

            array_unshift($entries, self::exceptionEntry(
                $current::class.($message === '' ? '' : ': '.$message),
                $current->getFile().':'.$current->getLine(),
                $current->getTraceAsString(),
            ));
        }

        return implode(self::CHAINED_EXCEPTION, $entries);
    }

    public static function nullableText(?string $value): ?string
    {
        return $value === null ? null : self::text($value);
    }

    /**
     * `$describeThrowables` troca a mensagem da exceção pela descrição inteira, que é o que o
     * log precisa — ver `throwable()`.
     *
     * @param  array<array-key, mixed>  $values
     * @return array<array-key, mixed>
     */
    public static function values(array $values, bool $describeThrowables = false): array
    {
        return (new self($describeThrowables))->scrubValues($values);
    }

    public static function value(string $key, mixed $value, bool $describeThrowables = false): mixed
    {
        return (new self($describeThrowables))->scrubValue($key, $value);
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @return array<array-key, mixed>
     */
    private function scrubValues(array $values): array
    {
        $scrubbed = [];

        foreach ($values as $key => $value) {
            $target = self::distinctKey($scrubbed, self::scrubKey($key));
            $scrubbed[$target] = $this->scrubValue((string) $key, $value);
        }

        return $scrubbed;
    }

    /** @param  array<array-key, mixed>  $scrubbed */
    private static function distinctKey(array $scrubbed, int|string $key): int|string
    {
        if (! array_key_exists($key, $scrubbed)) {
            return $key;
        }

        $suffix = 2;

        while (array_key_exists($key.'-'.$suffix, $scrubbed)) {
            $suffix++;
        }

        return $key.'-'.$suffix;
    }

    private static function scrubKey(int|string $key): int|string
    {
        $text = (string) $key;
        $scrubbed = self::text($text);

        return $scrubbed === $text ? $key : $scrubbed;
    }

    private function scrubValue(string $key, mixed $value): mixed
    {
        if (self::isSensitive($key)) {
            return self::REDACTED;
        }

        if ($this->depth >= self::MAX_DEPTH || $this->budget <= 0) {
            return self::REDACTED;
        }

        $this->budget--;
        $this->depth++;

        try {
            return match (true) {
                is_array($value) => $this->scrubValues($value),
                is_string($value) => self::text($value),
                $value instanceof Throwable => $this->throwable($value),
                is_object($value) => $this->object($value),
                default => $value,
            };
        } finally {
            $this->depth--;
        }
    }

    private function throwable(Throwable $exception): mixed
    {
        if (! $this->describeThrowables) {
            return self::text($exception->getMessage());
        }

        $previous = $exception->getPrevious();

        return $this->scrubValues([
            'class' => $exception::class,
            'message' => $exception->getMessage(),
            'origin' => $exception->getFile().':'.$exception->getLine(),
            'trace' => self::trace($exception->getTraceAsString()),
            ...($previous === null ? [] : ['previous' => $previous]),
        ]);
    }

    /**
     * Objeto precisa virar array ou texto **antes** do filtro, senão atravessa inteiro: nem a
     * barreira de chave o alcança (a chave que o guarda costuma ser inocente, `cliente`) nem a
     * de texto (ele ainda não é string aqui). Quem o serializa é o formatter, depois de tudo.
     */
    private function object(object $value): mixed
    {
        if ($this->onPath->contains($value)) {
            return self::REDACTED;
        }

        $this->onPath->attach($value);

        try {
            return $this->reduce($value);
        } finally {
            $this->onPath->detach($value);
        }
    }

    private function reduce(object $value): mixed
    {
        try {
            $reduced = match (true) {
                $value instanceof BackedEnum => $value->value,
                $value instanceof UnitEnum => $value->name,
                $value instanceof DateTimeInterface => $value->format(DateTimeInterface::ATOM),
                $value instanceof Arrayable => $value->toArray(),
                $value instanceof JsonSerializable => $value->jsonSerialize(),
                $value instanceof Jsonable => json_decode($value->toJson(), true),
                $value instanceof Stringable => (string) $value,
                $value::class === stdClass::class => (array) $value,
                default => null,
            };
        } catch (Throwable) {
            return self::REDACTED;
        }

        return match (true) {
            is_array($reduced) => $this->scrubValues($reduced),
            is_string($reduced) => self::text($reduced),
            is_scalar($reduced) => $reduced,
            default => self::REDACTED,
        };
    }

    /**
     * @param  array<string, string>  $tags
     * @return array<string, string>
     */
    public static function tags(array $tags): array
    {
        foreach ($tags as $key => $value) {
            $tags[$key] = self::isSensitive($key) ? self::REDACTED : self::text((string) $value);
        }

        return $tags;
    }

    public static function urlPart(string $value): string
    {
        [$path, $queryString] = array_pad(explode('?', $value, 2), 2, null);

        if ($queryString === null) {
            return str_contains($path, '=') ? self::queryString($path) : self::text($path);
        }

        return self::text($path).'?'.self::queryString($queryString);
    }

    public static function body(mixed $body): mixed
    {
        if (is_array($body)) {
            return self::values($body);
        }

        if (! is_string($body) || $body === '') {
            return $body;
        }

        $decoded = json_decode($body, true);

        return is_array($decoded) ? self::values($decoded) : self::REDACTED;
    }

    private static function isSensitive(string $key): bool
    {
        foreach (self::candidates($key) as $candidate) {
            foreach (self::SENSITIVE_KEYS as $sensitive) {
                if (str_starts_with($candidate, $sensitive)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * A chave normalizada inteira mais suas partes: a inteira pega `skin_observations`, as
     * partes pegam `dadosCliente.email` e `X-Auth-Token`.
     *
     * @return list<string>
     */
    private static function candidates(string $key): array
    {
        $separated = mb_strtolower(preg_replace('/(?<!^)[A-Z]/', '_$0', $key) ?? $key);
        $tokens = preg_split('/[^a-z0-9]+/', $separated, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return [$separated, ...$tokens];
    }

    private static function queryString(string $queryString): string
    {
        parse_str($queryString, $params);

        $scrubbed = self::values($params);

        return $scrubbed === $params ? $queryString : http_build_query($scrubbed);
    }

    private static function chainedException(string $exception): string
    {
        [$header, $trace] = array_pad(explode(self::STACK_TRACE, $exception, 2), 2, null);

        if (preg_match(self::EXCEPTION_ORIGIN, $header, $parts) !== 1) {
            return self::exceptionEntry($header, null, $trace);
        }

        return self::exceptionEntry($parts[1], $parts[2], $trace);
    }

    private static function exceptionEntry(string $heading, ?string $origin, ?string $trace): string
    {
        $entry = self::text($heading).($origin === null ? '' : ' in '.$origin);

        return $trace === null ? $entry : $entry.self::STACK_TRACE.self::trace($trace);
    }

    private static function trace(string $trace): string
    {
        return implode("\n", array_map(self::traceLine(...), explode("\n", $trace)));
    }

    private static function traceLine(string $line): string
    {
        if (preg_match(self::TRACE_END, $line) === 1) {
            return $line;
        }

        if (preg_match(self::TRACE_FRAME, $line, $parts) !== 1) {
            return self::REDACTED;
        }

        $name = self::callName($parts[2]);

        return $name === null ? $parts[1].self::REDACTED : self::text($parts[1].$name.'()');
    }

    private static function callName(string $call): ?string
    {
        $depth = 0;

        foreach (str_split($call) as $offset => $character) {
            $depth += match ($character) {
                '{' => 1,
                '}' => -1,
                default => 0,
            };

            if ($character === '(' && $depth === 0) {
                return $offset === 0 ? null : substr($call, 0, $offset);
            }
        }

        return null;
    }

    private static function cutSqlBindings(string $value): string
    {
        $before = strstr($value, self::SQL_MARKER, true);

        if ($before === false) {
            return $value;
        }

        $closing = str_ends_with($value, ')') ? ')' : '';

        return $before.self::SQL_MARKER.self::REDACTED.$closing;
    }
}
