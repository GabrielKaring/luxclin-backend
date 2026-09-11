<?php

declare(strict_types=1);

namespace App\Services\Observability;

final class IpRedactor
{
    private const RUN = '/[0-9a-f:.]{3,}/i';

    private const MAX_LENGTH = 45;

    public const SCAN_BUDGET = 2048;

    private const DOTTED_QUAD = '/\d{1,3}(?:\.\d{1,3}){3}/';

    public static function redact(string $value): string
    {
        $budget = self::SCAN_BUDGET;

        return preg_replace_callback(
            self::RUN,
            static function (array $match) use (&$budget): string {
                return self::redactSpan($match[0], $budget);
            },
            $value
        ) ?? PiiScrubber::REDACTED;
    }

    private static function redactSpan(string $run, int &$budget): string
    {
        if (! self::mayHoldIp($run)) {
            return $run;
        }

        $length = strlen($run);

        if ($length > $budget) {
            $budget = 0;

            return PiiScrubber::REDACTED;
        }

        $budget -= $length;
        $start = self::firstOffset($run);

        return $start === null
            ? $run
            : substr($run, 0, $start).PiiScrubber::REDACTED.substr($run, self::lastEnd($run));
    }

    private static function mayHoldIp(string $run): bool
    {
        return str_contains($run, ':') || preg_match(self::DOTTED_QUAD, $run) === 1;
    }

    private static function firstOffset(string $run): ?int
    {
        $length = strlen($run);

        for ($start = 0; $start < $length; $start++) {
            for ($end = min($length, $start + self::MAX_LENGTH); $end > $start; $end--) {
                if (self::isIp(substr($run, $start, $end - $start))) {
                    return $start;
                }
            }
        }

        return null;
    }

    private static function lastEnd(string $run): int
    {
        $length = strlen($run);

        for ($end = $length; $end > 0; $end--) {
            for ($start = max(0, $end - self::MAX_LENGTH); $start < $end; $start++) {
                if (self::isIp(substr($run, $start, $end - $start))) {
                    return $end;
                }
            }
        }

        return 0;
    }

    /**
     * `Classe::método` do PHP é indistinguível de IPv6 comprimido, então o critério é o dígito:
     * a forma com `:` só é endereço se tiver algum dígito ou mais de dois `:`.
     */
    private static function isIp(string $value): bool
    {
        if (filter_var($value, FILTER_VALIDATE_IP) === false) {
            return false;
        }

        if (! str_contains($value, ':')) {
            return true;
        }

        return preg_match('/\d/', $value) === 1 || substr_count($value, ':') > 2;
    }
}
