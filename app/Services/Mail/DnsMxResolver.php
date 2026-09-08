<?php

declare(strict_types=1);

namespace App\Services\Mail;

use App\Services\Mail\Contracts\MxResolverInterface;
use Illuminate\Support\Facades\Cache;

/**
 * Resolvedor de MX pelo DNS do sistema.
 *
 * **Não há controle de prazo.** O `dns_get_record` usa o resolvedor do sistema
 * e não aceita timeout; o que existe é o do `/etc/resolv.conf`. Como esta
 * consulta roda dentro da validação de rota pública, com domínio escolhido por
 * quem chama, **todo resultado é cacheado, inclusive a falha** — sem isso um
 * domínio que dá SERVFAIL paga o prazo do resolvedor a cada requisição e
 * prende worker de PHP-FPM, o que é exaustão de recurso disparável de fora.
 *
 * Os três prazos são deliberadamente diferentes, pelo custo do erro:
 *
 * - **tem MX** vale uma hora. É a resposta estável e a mais comum.
 * - **não tem MX** vale cinco minutos, porque é a que pode virar boa: domínio
 *   que publica MX depois de ser recusado precisa ser aceito logo, e não em uma
 *   hora, senão a recuperação parece bug.
 * - **não deu para consultar** vale um minuto: o bastante para absorver a
 *   rajada, pouco o bastante para não ficar cego durante um soluço de rede.
 */
class DnsMxResolver implements MxResolverInterface
{
    private const TTL_WITH_MX_MINUTES = 60;

    private const TTL_WITHOUT_MX_MINUTES = 5;

    private const TTL_UNRESOLVED_SECONDS = 60;

    public function hasMailExchanger(string $domain): ?bool
    {
        $cached = Cache::get($this->key($domain));

        // A chave guarda os três estados, e o `null` precisa de sentinela porque
        // `Cache::get` já devolve `null` para chave ausente — sem ele, "não deu
        // para consultar" e "nunca consultei" seriam indistinguíveis. Valor
        // estranho na chave volta a consultar em vez de estourar tipo.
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
        // O silenciador é deliberado: domínio inexistente e falha temporária
        // fazem o `dns_get_record` emitir warning, e o warning não é erro de
        // programação — é a resposta, que a função devolve no retorno. O caso
        // de falha não fica invisível: sobe como `null` e a Rule o registra.
        $records = @dns_get_record($domain, DNS_MX);

        if ($records === false) {
            return null;
        }

        // MX nulo da RFC 7505: o domínio publica um registro cujo alvo é a raiz
        // justamente para declarar que **não** recebe e-mail. Contar o registro
        // sem olhar o alvo leria essa declaração como o contrário do que ela diz.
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
