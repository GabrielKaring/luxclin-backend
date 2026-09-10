<?php

declare(strict_types=1);

namespace App\Services\Observability;

use Sentry\Breadcrumb;
use Sentry\Event;
use Sentry\UserDataBag;
use Throwable;

final class SentryScrubber
{
    private const REDACTED = '[filtrado]';

    /**
     * Comparadas por prefixo contra a chave inteira e contra cada token dela, nunca por trecho
     * solto: `cep` dentro de `accept` apagaria o que serve para depurar.
     */
    private const SENSITIVE_KEYS = [
        'anamnese',
        'address',
        'applied_product',
        'authorization',
        'birth',
        'card',
        'celular',
        'cep',
        'cnpj',
        'cookie',
        'cpf',
        'diagnostic',
        'document',
        'email',
        'endereco',
        'filename',
        'gender',
        'guardian',
        'input',
        'ip',
        'name',
        'nascimento',
        'note',
        'observacao',
        'observation',
        'password',
        'phone',
        'prontuario',
        'reason',
        'recipient',
        'search',
        'secret',
        'senha',
        'signature',
        'skin_observation',
        'telefone',
        'token',
        'username',
        'zip',
    ];

    /** Trecho a partir do qual a mensagem de erro de banco passa a repetir os bindings. */
    private const SQL_MARKER = ', SQL: ';

    /**
     * O Postgres devolve o valor conflitante nestas linhas, e elas vêm antes do SQL: um
     * `DETAIL: Key (email)=(...) already exists` de índice único entrega o dado inteiro.
     */
    private const DB_DETAIL_LINES = '/^(DETAIL|CONTEXT|HINT):.*$/im';

    /**
     * Corrida de caracteres que podem compor um endereço; quem decide é o `filter_var`. Recorte
     * por classe, e não por contagem de grupos: contar grupos põe teto no trecho examinado, e
     * prefixo hex longo empurrava o último grupo do endereço para fora dele.
     */
    private const IP_RUN = '/[0-9a-f:.]{3,}/i';

    /** Maior tamanho possível de um endereço em texto, o que limita o trecho a conferir. */
    private const IP_MAX_LENGTH = 45;

    private const DOTTED_QUAD = '/\d{1,3}(?:\.\d{1,3}){3}/';

    /**
     * Última barreira, para mensagem livre: a aplicação monta texto interpolando e-mail e
     * documento ("O e-mail X já está em uso"), e ali não existe chave para inspecionar.
     */
    private const TEXT_PATTERNS = [
        // E-mail.
        '/[\w.+-]+@[\w-]+\.[\w.-]{2,}/i',
        // CPF: os 11 dígitos crus não colidem com epoch, que tem 10 ou 13.
        '/\b\d{3}\.\d{3}\.\d{3}-\d{2}\b|\b\d{11}\b/',
        // CNPJ e telefone só com pontuação. A corrida de dígitos sem separador seria
        // indistinguível de epoch e de id numérico, e apagaria o dado de diagnóstico:
        // o `expires` da URL assinada da foto clínica é epoch de 10 dígitos. Sem
        // pontuação, quem cobre esses dois é a chave (`cnpj`, `document`, `phone`).
        '/\b\d{2}\.\d{3}\.\d{3}\/\d{4}-\d{2}\b/',
        '/(?:\+?55[\s-])?(?:\(\d{2}\)\s?|\b\d{2}[\s-])9?\d{4}[\s-]?\d{4}\b/',
    ];

    public static function scrubEvent(Event $event): Event
    {
        $event->setRequest(self::scrubRequest($event->getRequest()));
        $event->setExtra(self::scrubArray($event->getExtra()));
        $event->setTags(self::scrubTags($event->getTags()));
        $event->setBreadcrumb(array_map(self::scrubBreadcrumb(...), $event->getBreadcrumbs()));

        foreach ($event->getSpans() as $span) {
            $span->setDescription(self::scrubNullableText($span->getDescription()));
            $span->setData(self::scrubArray($span->getData()));
            $span->setTags(self::scrubTags($span->getTags()));
        }

        foreach ($event->getExceptions() as $exception) {
            $exception->setValue(self::scrubText($exception->getValue()));
        }

        foreach ($event->getContexts() as $name => $data) {
            $event->setContext($name, self::scrubArray($data));
        }

        $message = $event->getMessage();

        if ($message !== null) {
            $event->setMessage(
                self::scrubText($message),
                self::scrubArray($event->getMessageParams()),
                self::scrubNullableText($event->getMessageFormatted()),
            );
        }

        $user = $event->getUser();

        if ($user !== null) {
            $event->setUser(new UserDataBag($user->getId()));
        }

        return $event;
    }

    /** Breadcrumb de log e de query carrega o contexto que a aplicação passou. */
    public static function scrubBreadcrumb(Breadcrumb $breadcrumb): Breadcrumb
    {
        foreach ($breadcrumb->getMetadata() as $key => $value) {
            $breadcrumb = $breadcrumb->withMetadata($key, self::scrubValue($key, $value));
        }

        $message = $breadcrumb->getMessage();

        return $message === null ? $breadcrumb : $breadcrumb->withMessage(self::scrubText($message));
    }

    /**
     * Mensagem de erro é texto livre e não tem chave para inspecionar, então passa pelas
     * três barreiras: o SQL interpolado pela `QueryException`, as linhas de detalhe do
     * Postgres e os padrões de e-mail e documento.
     */
    private static function scrubText(string $message): string
    {
        $message = self::cutSqlBindings($message);
        // Falha fechada: se o PCRE errar, some com o texto em vez de deixá-lo cru.
        $message = preg_replace(self::DB_DETAIL_LINES, '$1: '.self::REDACTED, $message) ?? self::REDACTED;
        $message = preg_replace(self::TEXT_PATTERNS, self::REDACTED, $message) ?? self::REDACTED;

        return self::redactIps($message);
    }

    private static function redactIps(string $message): string
    {
        return preg_replace_callback(
            self::IP_RUN,
            static fn (array $match): string => self::redactIpSpan($match[0]),
            $message
        ) ?? self::REDACTED;
    }

    /**
     * Redige do primeiro ao último caractere da corrida que participe de algum endereço válido.
     * Escolher um único trecho não serve: o pedaço contaminado pela palavra vizinha chega a
     * formar endereço válido mais longo que o real, deixando o grupo final de fora.
     */
    private static function redactIpSpan(string $run): string
    {
        if (! str_contains($run, ':') && preg_match(self::DOTTED_QUAD, $run) !== 1) {
            return $run;
        }

        $start = self::firstIpOffset($run);

        if ($start === null) {
            return $run;
        }

        return substr($run, 0, $start).self::REDACTED.substr($run, self::lastIpEnd($run));
    }

    /** Menor posição da corrida que participa de um endereço válido. */
    private static function firstIpOffset(string $run): ?int
    {
        $length = strlen($run);

        for ($start = 0; $start < $length; $start++) {
            for ($end = min($length, $start + self::IP_MAX_LENGTH); $end > $start; $end--) {
                if (self::isIp(substr($run, $start, $end - $start))) {
                    return $start;
                }
            }
        }

        return null;
    }

    /** Maior posição final da corrida que participa de um endereço válido. */
    private static function lastIpEnd(string $run): int
    {
        $length = strlen($run);

        for ($end = $length; $end > 0; $end--) {
            for ($start = max(0, $end - self::IP_MAX_LENGTH); $start < $end; $start++) {
                if (self::isIp(substr($run, $start, $end - $start))) {
                    return $end;
                }
            }
        }

        return 0;
    }

    private static function isIp(string $value): bool
    {
        return filter_var($value, FILTER_VALIDATE_IP) !== false;
    }

    private static function scrubNullableText(?string $message): ?string
    {
        return $message === null ? null : self::scrubText($message);
    }

    private static function cutSqlBindings(string $message): string
    {
        $before = strstr($message, self::SQL_MARKER, true);

        if ($before === false) {
            return $message;
        }

        $closing = str_ends_with($message, ')') ? ')' : '';

        return $before.self::SQL_MARKER.self::REDACTED.$closing;
    }

    /**
     * @param  array<string, mixed>  $request
     * @return array<string, mixed>
     */
    private static function scrubRequest(array $request): array
    {
        // Cookie de sessão e variável de ambiente não ajudam a depurar erro de API.
        unset($request['cookies'], $request['env']);

        if (isset($request['headers']) && is_array($request['headers'])) {
            $request['headers'] = self::scrubArray($request['headers']);
        }

        // A URL montada pelo SDK já vem com a query string, então filtrar só a chave
        // `query_string` deixaria o valor passar pela outra porta.
        foreach (['url', 'query_string'] as $key) {
            if (isset($request[$key]) && is_string($request[$key])) {
                $request[$key] = self::scrubUrlPart($request[$key]);
            }
        }

        if (isset($request['data'])) {
            $request['data'] = self::scrubBody($request['data']);
        }

        return $request;
    }

    private static function scrubUrlPart(string $value): string
    {
        [$path, $queryString] = array_pad(explode('?', $value, 2), 2, null);

        if ($queryString === null) {
            // Sem `?` o valor é a própria query string, como o SDK entrega em `query_string`.
            return self::scrubQueryString($path);
        }

        return $path.'?'.self::scrubQueryString($queryString);
    }

    private static function scrubQueryString(string $queryString): string
    {
        parse_str($queryString, $params);

        $scrubbed = self::scrubArray($params);

        return $scrubbed === $params ? $queryString : http_build_query($scrubbed);
    }

    /**
     * O SDK entrega o corpo como array quando consegue interpretá-lo, e como string crua
     * quando não: é o caso de `Content-Type: application/json; charset=utf-8`, que ele
     * compara por igualdade. Sem chave para inspecionar, o corpo inteiro sai.
     */
    private static function scrubBody(mixed $body): mixed
    {
        if (is_array($body)) {
            return self::scrubArray($body);
        }

        if (! is_string($body) || $body === '') {
            return $body;
        }

        $decoded = json_decode($body, true);

        return is_array($decoded) ? self::scrubArray($decoded) : self::REDACTED;
    }

    /**
     * @param  array<string, string>  $tags
     * @return array<string, string>
     */
    private static function scrubTags(array $tags): array
    {
        foreach ($tags as $key => $value) {
            $tags[$key] = self::isSensitive($key) ? self::REDACTED : self::scrubText((string) $value);
        }

        return $tags;
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @return array<array-key, mixed>
     */
    private static function scrubArray(array $values): array
    {
        foreach ($values as $key => $value) {
            $values[$key] = self::scrubValue((string) $key, $value);
        }

        return $values;
    }

    private static function scrubValue(string $key, mixed $value): mixed
    {
        if (self::isSensitive($key)) {
            return self::REDACTED;
        }

        if (is_array($value)) {
            return self::scrubArray($value);
        }

        if ($value instanceof Throwable) {
            return self::scrubText($value->getMessage());
        }

        return is_string($value) ? self::scrubText($value) : $value;
    }

    private static function isSensitive(string $key): bool
    {
        foreach (self::candidates($key) as $candidate) {
            foreach (self::SENSITIVE_KEYS as $sensitive) {
                // Prefixo, e não igualdade, para o plural e as variações caírem juntos:
                // `emails`, `birthdate`, `cardholder`.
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
}
