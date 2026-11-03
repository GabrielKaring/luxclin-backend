<?php

declare(strict_types=1);

namespace App\Support;

use Generator;

final class CsvReader
{
    private const LEGACY_ENCODING = 'Windows-1252';

    private const QUOTE = '"';

    private const BLANK_BYTES = " \t\n\r\v\f\0";

    private const NBSP = "\xC2\xA0";

    private string $separator = ';';

    /** @var list<string>|null */
    private ?array $header = null;

    private int $lastLine = 0;

    /**
     * @param  resource  $stream
     */
    public function __construct(private readonly mixed $stream) {}

    /**
     * @return list<string>
     */
    public function header(): array
    {
        if ($this->header !== null) {
            return $this->header;
        }

        $this->header = [];

        while (($raw = $this->nextHeaderCandidate()) !== null) {
            $this->separator = $this->detectSeparator($raw);
            $cells = $this->clean(str_getcsv($raw, $this->separator, self::QUOTE, ''));

            if (! $this->isBlank($cells)) {
                $this->header = $cells;

                break;
            }
        }

        return $this->header;
    }

    /**
     * @return Generator<int, list<string>>
     */
    public function records(int $fromLine = 1): Generator
    {
        $this->header();

        while (($cells = fgetcsv($this->stream, null, $this->separator, self::QUOTE, '')) !== false) {
            $line = $this->lastLine + 1;
            $this->lastLine += 1 + substr_count(implode('', $cells), "\n");

            if ($line < $fromLine) {
                continue;
            }

            $cells = $this->clean($cells);

            if (! $this->isBlank($cells)) {
                yield $line => $cells;
            }
        }
    }

    public function count(): int
    {
        return iterator_count($this->records());
    }

    private function nextHeaderCandidate(): ?string
    {
        $raw = $this->nextPhysicalLine();

        if ($raw === null) {
            return null;
        }

        while (substr_count($raw, self::QUOTE) % 2 === 1 && ($more = $this->nextPhysicalLine()) !== null) {
            $raw .= $more;
        }

        return rtrim($raw, "\r\n");
    }

    private function nextPhysicalLine(): ?string
    {
        $raw = fgets($this->stream);

        if ($raw === false) {
            return null;
        }

        $this->lastLine++;

        if ($this->lastLine === 1 && str_starts_with($raw, CsvDocument::BOM)) {
            return substr($raw, strlen(CsvDocument::BOM));
        }

        return $raw;
    }

    private function detectSeparator(string $raw): string
    {
        $unquoted = (string) preg_replace('/"[^"]*"/', '', $raw);

        return substr_count($unquoted, ',') > substr_count($unquoted, ';') ? ',' : ';';
    }

    /**
     * @param  list<string|null>  $cells
     * @return list<string>
     */
    private function clean(array $cells): array
    {
        $cells = array_map(static fn (?string $cell): string => (string) $cell, $cells);

        if (! mb_check_encoding(implode($this->separator, $cells), 'UTF-8')) {
            $cells = array_map(
                static fn (string $cell): string => mb_convert_encoding($cell, 'UTF-8', self::LEGACY_ENCODING),
                $cells,
            );
        }

        return array_map($this->cell(...), $cells);
    }

    private function cell(string $value): string
    {
        $value = $this->trim($value);

        if (! str_starts_with($value, "'")) {
            return $value;
        }

        $neutralized = $this->trim(substr($value, 1));

        if ($neutralized === '' || strpbrk($neutralized[0], CsvDocument::FORMULA_TRIGGERS) === false) {
            return $value;
        }

        return $neutralized;
    }

    private function trim(string $value): string
    {
        $start = 0;
        $end = strlen($value);

        while ($start < $end) {
            if (str_contains(self::BLANK_BYTES, $value[$start])) {
                $start++;
            } elseif ($end - $start >= 2 && substr_compare($value, self::NBSP, $start, 2) === 0) {
                $start += 2;
            } else {
                break;
            }
        }

        while ($end > $start) {
            if (str_contains(self::BLANK_BYTES, $value[$end - 1])) {
                $end--;
            } elseif ($end - $start >= 2 && substr_compare($value, self::NBSP, $end - 2, 2) === 0) {
                $end -= 2;
            } else {
                break;
            }
        }

        return substr($value, $start, $end - $start);
    }

    /**
     * @param  list<string>  $cells
     */
    private function isBlank(array $cells): bool
    {
        return implode('', $cells) === '';
    }
}
