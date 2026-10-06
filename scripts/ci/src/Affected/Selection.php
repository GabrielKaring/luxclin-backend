<?php

declare(strict_types=1);

namespace Ci\Affected;

final readonly class Selection
{
    /**
     * @param  list<string>  $tests
     * @param  list<string>  $unmapped  PHP alterado que não é teste da suíte nem aparece no mapa
     */
    private function __construct(
        public array $tests,
        public ?string $fallbackReason,
        public array $unmapped,
    ) {}

    /**
     * @param  list<string>  $tests
     * @param  list<string>  $unmapped
     */
    public static function of(array $tests, array $unmapped): self
    {
        return new self($tests, null, $unmapped);
    }

    /**
     * @param  list<string>  $unmapped
     */
    public static function fallback(string $reason, array $unmapped = []): self
    {
        return new self([], $reason, $unmapped);
    }

    public function isFallback(): bool
    {
        return $this->fallbackReason !== null;
    }
}
