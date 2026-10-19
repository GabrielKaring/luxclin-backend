<?php

declare(strict_types=1);

use Symfony\Component\Finder\Finder;

const SERVICE_ARCHITECTURE_WRITE_METHODS = [
    'save', 'update', 'delete', 'forceDelete', 'push', 'touch', 'increment', 'decrement',
    'restore', 'saveQuietly', 'updateQuietly', 'deleteQuietly',
];

const SERVICE_ARCHITECTURE_MODELS_NAMESPACE = 'App\\Models\\';

/**
 * @param  list<array{0: int, 1: string, 2: int}|string>  $tokens
 * @return list<array{0: int, 1: string, 2: int}|string>
 */
function serviceArchitectureSignificantTokens(array $tokens): array
{
    return array_values(array_filter(
        $tokens,
        fn ($token): bool => ! is_array($token) || ! in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true),
    ));
}

/**
 * @param  list<array{0: int, 1: string, 2: int}|string>  $tokens
 * @return list<string>
 */
function serviceArchitectureImportedModelAliases(array $tokens): array
{
    $aliases = [];
    $count = count($tokens);

    for ($i = 0; $i < $count; $i++) {
        if (! is_array($tokens[$i]) || $tokens[$i][0] !== T_USE) {
            continue;
        }

        $name = $tokens[$i + 1] ?? null;

        if (! is_array($name) || ! in_array($name[0], [T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)) {
            continue;
        }

        $fqcn = ltrim($name[1], '\\');

        if (! str_starts_with($fqcn, SERVICE_ARCHITECTURE_MODELS_NAMESPACE)) {
            continue;
        }

        $next = $tokens[$i + 2] ?? null;
        $alias = is_array($next) && $next[0] === T_AS && is_array($tokens[$i + 3] ?? null)
            ? $tokens[$i + 3][1]
            : substr($fqcn, strrpos($fqcn, '\\') + 1);

        $aliases[] = $alias;
    }

    return $aliases;
}

/**
 * @return list<int>
 */
function serviceArchitectureOffendingLines(string $source): array
{
    $tokens = serviceArchitectureSignificantTokens(token_get_all($source));
    $modelAliases = serviceArchitectureImportedModelAliases($tokens);
    $lines = [];
    $count = count($tokens);

    for ($i = 0; $i + 3 < $count; $i++) {
        $receiver = $tokens[$i];
        $operator = $tokens[$i + 1];
        $method = $tokens[$i + 2];
        $call = $tokens[$i + 3];

        if (! is_array($receiver) || ! is_array($operator) || ! is_array($method) || $call !== '(') {
            continue;
        }

        $isInstanceWrite = $receiver[0] === T_VARIABLE
            && $receiver[1] !== '$this'
            && in_array($operator[0], [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR], true)
            && $method[0] === T_STRING
            && in_array($method[1], SERVICE_ARCHITECTURE_WRITE_METHODS, true);

        $isModelStaticCall = $operator[0] === T_DOUBLE_COLON
            && $method[0] === T_STRING
            && (
                ($receiver[0] === T_STRING && in_array($receiver[1], $modelAliases, true))
                || (in_array($receiver[0], [T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)
                    && str_starts_with(ltrim($receiver[1], '\\'), SERVICE_ARCHITECTURE_MODELS_NAMESPACE))
            );

        if ($isInstanceWrite || $isModelStaticCall) {
            $lines[] = $receiver[2];
        }
    }

    return $lines;
}

it('não admite escrita Eloquent nem chamada estática de model dentro de app/Services', function (): void {
    $offenders = [];

    foreach (Finder::create()->files()->in(app_path('Services'))->name('*.php') as $file) {
        foreach (serviceArchitectureOffendingLines($file->getContents()) as $line) {
            $offenders[] = "app/Services/{$file->getRelativePathname()}:{$line}";
        }
    }

    expect($offenders)->toBe([], "Escrita no banco fora de Repository:\n".implode("\n", $offenders));
});

it('reconhece como violação a escrita sobre variável e a chamada estática de model importado', function (string $source, array $lines): void {
    expect(serviceArchitectureOffendingLines($source))->toBe($lines);
})->with([
    'update sobre variável' => ["<?php\n\$record->update(['status' => 'x']);", [2]],
    'save com nullsafe' => ["<?php\n\$record?->save();", [2]],
    'model importado' => ["<?php\nuse App\\Models\\User;\nUser::query()->where('a', 1)->delete();", [3]],
    'model importado com alias' => ["<?php\nuse App\\Models\\User as Account;\nAccount::create([]);", [3]],
    'model totalmente qualificado' => ["<?php\n\\App\\Models\\User::create([]);", [2]],
]);

it('não acusa escrita sobre $this, encadeamento de fachada nem referência ::class de model', function (string $source): void {
    expect(serviceArchitectureOffendingLines($source))->toBe([]);
})->with([
    'increment sobre $this' => ["<?php\n\$this->increment('x');"],
    'delete encadeado em fachada' => ["<?php\nuse Illuminate\\Support\\Facades\\Storage;\nStorage::disk('local')->delete('a');"],
    'delete em Repository injetado' => ["<?php\n\$this->records->delete(\$record);"],
    'class constant de model' => ["<?php\nuse App\\Models\\User;\n\$type = User::class;"],
    'leitura de propriedade antes de update de Repository' => ["<?php\n\$this->records->update(\$record, ['a' => \$record->status]);"],
]);
