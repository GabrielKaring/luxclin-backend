<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;

final class RequestDocumentation
{
    private const SOURCES = ['queryParameters', 'bodyParameters'];

    /**
     * Parâmetros que a validação aceita, na forma como o consumidor os envia:
     * a chave-raiz de cada regra, mais o `<campo>_confirmation` que a regra
     * `confirmed` passa a exigir sem aparecer como chave própria em rules().
     *
     * @return list<string>
     */
    public static function validatedParameterNames(FormRequest $request): array
    {
        $names = [];

        foreach ($request->rules() as $field => $rules) {
            $root = Str::before((string) $field, '.');
            $names[] = $root;

            foreach (self::ruleTokens($rules) as $token) {
                if (Str::before($token, ':') === 'confirmed') {
                    $names[] = $root.'_confirmation';
                }
            }
        }

        return array_values(array_unique($names));
    }

    /**
     * Parâmetros que o Scribe publica na documentação do endpoint.
     *
     * @return list<string>
     */
    public static function documentedParameterNames(FormRequest $request): array
    {
        $documented = [];

        foreach (self::documentedParameters($request) as $source) {
            $documented = [...$documented, ...array_keys($source)];
        }

        return array_values(array_unique($documented));
    }

    /**
     * Blocos de documentação declarados pelo request, indexados pelo método de origem.
     *
     * @return array<string, array<string, array<string, mixed>>>
     */
    public static function documentedParameters(FormRequest $request): array
    {
        $parameters = [];

        foreach (self::SOURCES as $source) {
            if (method_exists($request, $source)) {
                $parameters[$source] = $request->{$source}();
            }
        }

        return $parameters;
    }

    /**
     * O payload que a documentação publica como exemplo, montado como o
     * consumidor o montaria ao copiar o exemplo de cada parâmetro.
     *
     * @return array<string, mixed>
     */
    public static function examplePayload(FormRequest $request): array
    {
        $payload = [];

        foreach (self::documentedParameters($request) as $source) {
            foreach ($source as $parameter => $meta) {
                if (array_key_exists('example', $meta)) {
                    $payload[$parameter] = $meta['example'];
                }
            }
        }

        return $payload;
    }

    /**
     * As regras do request sem as que dependem de estado externo ao payload
     * (sessão autenticada, linha no banco), que nenhum exemplo estático satisfaz.
     *
     * @param  list<string>  $excluded
     * @return array<string, list<mixed>>
     */
    public static function rulesWithout(FormRequest $request, array $excluded): array
    {
        $rules = [];

        foreach ($request->rules() as $field => $fieldRules) {
            $kept = array_values(array_filter(
                is_array($fieldRules) ? $fieldRules : explode('|', (string) $fieldRules),
                fn (mixed $rule): bool => ! is_string($rule) || ! in_array($rule, $excluded, true),
            ));

            if ($kept !== []) {
                $rules[$field] = $kept;
            }
        }

        return $rules;
    }

    /**
     * @param  array<int, mixed>|string  $rules
     * @return list<string>
     */
    private static function ruleTokens(array|string $rules): array
    {
        return array_values(array_filter(
            is_array($rules) ? $rules : explode('|', $rules),
            'is_string',
        ));
    }
}
