<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Services\Mail\Contracts\MxResolverInterface;

/**
 * Resolvedor de MX sem rede, ligado por padrão no `TestCase`.
 *
 * O padrão é **aceitar todo domínio**, para que a validação nova não passe a
 * reprovar os endereços de exemplo espalhados pela suíte. Quem exercita a
 * recusa declara o domínio, e é sempre de forma explícita — teste que depende
 * do DNS do mundo real mede o mundo, não o código.
 */
class FakeMxResolver implements MxResolverInterface
{
    /** @var array<string, bool|null> */
    private array $answers = [];

    private ?bool $default = true;

    /**
     * Quantas consultas chegaram, por domínio. Serve para provar que endereço
     * malformado não chega a consultar, e para o teste de cache.
     *
     * @var array<string, int>
     */
    private array $calls = [];

    public function hasMailExchanger(string $domain): ?bool
    {
        $this->calls[$domain] = ($this->calls[$domain] ?? 0) + 1;

        return array_key_exists($domain, $this->answers)
            ? $this->answers[$domain]
            : $this->default;
    }

    /** Domínio que responde que não publica MX. */
    public function withoutMx(string ...$domains): self
    {
        foreach ($domains as $domain) {
            $this->answers[$domain] = false;
        }

        return $this;
    }

    public function withMx(string ...$domains): self
    {
        foreach ($domains as $domain) {
            $this->answers[$domain] = true;
        }

        return $this;
    }

    /** Domínio cuja consulta não conclui, o caso em que a Rule aceita. */
    public function unresolvable(string ...$domains): self
    {
        foreach ($domains as $domain) {
            $this->answers[$domain] = null;
        }

        return $this;
    }

    public function defaultTo(?bool $answer): self
    {
        $this->default = $answer;

        return $this;
    }

    public function callsFor(string $domain): int
    {
        return $this->calls[$domain] ?? 0;
    }
}
