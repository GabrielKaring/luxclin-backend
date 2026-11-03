<?php

declare(strict_types=1);

namespace App\Support;

use Closure;
use RuntimeException;

final class CsvSheet
{
    /** @var list<string>|null */
    private ?array $header = null;

    private ?int $rowCount = null;

    public function __construct(private readonly string $path) {}

    /**
     * @return list<string>
     */
    public function header(): array
    {
        return $this->header ??= $this->read(static fn (CsvReader $reader): array => $reader->header());
    }

    public function rowCount(): int
    {
        return $this->rowCount ??= $this->read(static fn (CsvReader $reader): int => $reader->count());
    }

    /**
     * @return resource
     */
    public function open(): mixed
    {
        $stream = fopen($this->path, 'rb');

        if ($stream === false) {
            throw new RuntimeException('O arquivo enviado não pôde ser lido.');
        }

        return $stream;
    }

    /**
     * @template T
     *
     * @param  Closure(CsvReader): T  $reading
     * @return T
     */
    private function read(Closure $reading): mixed
    {
        $stream = $this->open();

        try {
            return $reading(new CsvReader($stream));
        } finally {
            fclose($stream);
        }
    }
}
