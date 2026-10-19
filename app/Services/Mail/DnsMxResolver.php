<?php

declare(strict_types=1);

namespace App\Services\Mail;

use App\Services\Mail\Contracts\MxResolverInterface;
use Illuminate\Support\Facades\Cache;

/**
 * Resolvedor de MX pelo DNS do sistema.
 */
class DnsMxResolver implements MxResolverInterface
{
    private const TTL_WITH_MX_MINUTES = 60;

    private const TTL_WITHOUT_MX_MINUTES = 5;

    private const TTL_UNRESOLVED_SECONDS = 60;

    public function hasMailExchanger(string $domain): ?bool
    {
        $cached = Cache::get($this->key($domain));

        if (is_bool($cached) || $cached === 'sem-resposta') {
            return $cached === 'sem-resposta' ? null : $cached;
        }

        $resolved = $this->query($domain);

        Cache::put(
            $this->key($domain),
            $resolved ?? 'sem-resposta',
            $this->ttlFor($resolved),
        );

        return $resolved;
    }

    private function query(string $domain): ?bool
    {
        $records = @dns_get_record($domain, DNS_MX);

        if ($records === false) {
            return null;
        }

        $exchangers = array_filter(
            $records,
            static fn (array $record): bool => ! in_array(trim((string) ($record['target'] ?? '')), ['', '.'], true),
        );

        return $exchangers !== [];
    }

    private function ttlFor(?bool $resolved): \DateTimeInterface
    {
        return match ($resolved) {
            true => now()->addMinutes(self::TTL_WITH_MX_MINUTES),
            false => now()->addMinutes(self::TTL_WITHOUT_MX_MINUTES),
            null => now()->addSeconds(self::TTL_UNRESOLVED_SECONDS),
        };
    }

    private function key(string $domain): string
    {
        return 'mail:mx:'.$domain;
    }
}
