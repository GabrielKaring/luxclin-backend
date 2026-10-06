<?php

declare(strict_types=1);

namespace Ci\Console;

use InvalidArgumentException;

final readonly class Arguments
{
    /**
     * @param  array<string, string>  $options
     * @param  list<string>  $positionals
     */
    private function __construct(
        public string $command,
        private array $options,
        public array $positionals,
    ) {}

    /**
     * @param  list<string>  $argv
     */
    public static function parse(array $argv): self
    {
        $command = $argv[1] ?? '';
        $options = [];
        $positionals = [];

        foreach (array_slice($argv, 2) as $argument) {
            if (preg_match('/^--([\w-]+)=(.*)$/', $argument, $match) === 1) {
                $options[$match[1]] = $match[2];

                continue;
            }

            $positionals[] = $argument;
        }

        return new self($command, $options, $positionals);
    }

    public function option(string $name): ?string
    {
        return $this->options[$name] ?? null;
    }

    public function requiredOption(string $name): string
    {
        $value = $this->option($name);

        if ($value === null || $value === '') {
            throw new InvalidArgumentException("Opção obrigatória ausente: --{$name}=<valor>.");
        }

        return $value;
    }

    public function positiveIntOption(string $name): int
    {
        $value = $this->requiredOption($name);

        if (! ctype_digit($value) || (int) $value < 1) {
            throw new InvalidArgumentException("--{$name} precisa ser um inteiro positivo, recebeu '{$value}'.");
        }

        return (int) $value;
    }
}
