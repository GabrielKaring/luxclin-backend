<?php

declare(strict_types=1);

namespace App\Services\Mail {
    use Tests\Support\DnsQueryStub;

    /**
     * Sobrecarga de `dns_get_record` só para este arquivo: como PHP resolve
     * função sem namespace primeiro no namespace corrente, todo `DnsMxResolver`
     * instanciado depois deste arquivo ser carregado passa a consultar
     * `Tests\Support\DnsQueryStub` em vez do resolvedor de DNS do sistema. Não
     * reproduz timeout real nem SERVFAIL — só a forma do retorno que o PHP real
     * devolve (`array` ou `false`), que é o suficiente para exercitar o cache.
     */
    function dns_get_record(string $domain, int $type): array|false
    {
        DnsQueryStub::$calls++;

        return DnsQueryStub::$records;
    }
}

namespace {

    use App\Services\Mail\DnsMxResolver;
    use Illuminate\Support\Carbon;
    use Illuminate\Support\Facades\Cache;
    use Tests\Support\DnsQueryStub;

    beforeEach(function (): void {
        DnsQueryStub::reset();
        Carbon::setTestNow('2026-01-01 00:00:00');
    });

    afterEach(function (): void {
        Carbon::setTestNow();
    });

    function dnsResolver(): DnsMxResolver
    {
        return new DnsMxResolver;
    }

    it('não conta como servidor de e-mail o registro cujo alvo declara, pela RFC 7505, que o domínio não recebe e-mail', function (array $records, bool $expected): void {
        DnsQueryStub::$records = $records;

        expect(dnsResolver()->hasMailExchanger('exemplo.app.br'))->toBe($expected);
    })->with([
        'alvo raiz único' => [[['target' => '.']], false],
        'alvo vazio' => [[['target' => '']], false],
        'sem registro nenhum' => [[], false],
        'alvo real' => [[['target' => 'mx.exemplo.app.br']], true],
        'alvo raiz misto com um alvo real' => [[['target' => '.'], ['target' => 'mx.exemplo.app.br']], true],
    ]);

    it('cacheia domínio com MX por uma hora, e volta a consultar passado esse prazo', function (): void {
        DnsQueryStub::$records = [['target' => 'mx.exemplo.app.br']];
        $resolver = dnsResolver();

        expect($resolver->hasMailExchanger('exemplo.app.br'))->toBeTrue();
        expect(DnsQueryStub::$calls)->toBe(1);

        Carbon::setTestNow(now()->addMinutes(59));
        expect($resolver->hasMailExchanger('exemplo.app.br'))->toBeTrue();
        expect(DnsQueryStub::$calls)->toBe(1);

        Carbon::setTestNow(now()->addMinutes(2));
        expect($resolver->hasMailExchanger('exemplo.app.br'))->toBeTrue();
        expect(DnsQueryStub::$calls)->toBe(2);
    });

    it('cacheia domínio sem MX por cinco minutos, e volta a consultar passado esse prazo', function (): void {
        DnsQueryStub::$records = [];
        $resolver = dnsResolver();

        expect($resolver->hasMailExchanger('semmx.app.br'))->toBeFalse();
        expect(DnsQueryStub::$calls)->toBe(1);

        Carbon::setTestNow(now()->addMinutes(4));
        expect($resolver->hasMailExchanger('semmx.app.br'))->toBeFalse();
        expect(DnsQueryStub::$calls)->toBe(1);

        Carbon::setTestNow(now()->addMinutes(2));
        expect($resolver->hasMailExchanger('semmx.app.br'))->toBeFalse();
        expect(DnsQueryStub::$calls)->toBe(2);
    });

    it('cacheia consulta que não concluiu por um minuto, no sentinela, e volta a consultar passado esse prazo', function (): void {
        DnsQueryStub::$records = false;
        $resolver = dnsResolver();

        expect($resolver->hasMailExchanger('instavel.app.br'))->toBeNull();
        expect(DnsQueryStub::$calls)->toBe(1);
        expect(Cache::get('mail:mx:instavel.app.br'))->toBe('sem-resposta');

        Carbon::setTestNow(now()->addSeconds(59));
        expect($resolver->hasMailExchanger('instavel.app.br'))->toBeNull();
        expect(DnsQueryStub::$calls)->toBe(1);

        Carbon::setTestNow(now()->addSeconds(2));
        expect($resolver->hasMailExchanger('instavel.app.br'))->toBeNull();
        expect(DnsQueryStub::$calls)->toBe(2);
    });

    it('ignora valor de cache fora dos três estados válidos e volta a consultar em vez de estourar tipo', function (): void {
        Cache::put('mail:mx:lixo.app.br', 'valor-nunca-gravado-pelo-resolvedor', now()->addHour());
        DnsQueryStub::$records = [['target' => 'mx.lixo.app.br']];

        expect(dnsResolver()->hasMailExchanger('lixo.app.br'))->toBeTrue();
        expect(DnsQueryStub::$calls)->toBe(1);
    });

}
