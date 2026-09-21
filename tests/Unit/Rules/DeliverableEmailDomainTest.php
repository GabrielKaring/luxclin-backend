<?php

declare(strict_types=1);

use App\Rules\DeliverableEmailDomain;
use App\Services\Mail\Contracts\MxResolverInterface;
use Illuminate\Support\Facades\Log;
use Tests\Support\FakeMxResolver;

/**
 * Resolvedor que nunca deveria ser chamado: qualquer consulta indica que a
 * Rule tentou DNS antes de recusar um domínio já reservado por RFC.
 */
class ExplodingMxResolver implements MxResolverInterface
{
    public function hasMailExchanger(string $domain): ?bool
    {
        throw new RuntimeException("MxResolver consultado para {$domain}, mas o domínio é reservado.");
    }
}

function domainRuleFailure(string $email): ?string
{
    $message = null;

    (new DeliverableEmailDomain)->validate('email', $email, function (string $error) use (&$message): void {
        $message = $error;
    });

    return $message;
}

/** O duplo é ligado como singleton pelo TestCase; recuperá-lo aqui devolve a mesma instância que a Rule consulta. */
function fakeMx(): FakeMxResolver
{
    return app(MxResolverInterface::class);
}

it('recusa e nomeia o domínio quando a consulta confirma que ele não recebe e-mail', function (): void {
    fakeMx()->withoutMx('sememail.app.br');

    expect(domainRuleFailure('contato@sememail.app.br'))->toContain('sememail.app.br');
});

it('aceita quando a consulta confirma que o domínio publica MX', function (): void {
    fakeMx()->withMx('luxclin.app.br');

    expect(domainRuleFailure('ana@luxclin.app.br'))->toBeNull();
});

it('aceita e registra aviso quando a consulta de MX não conclui', function (): void {
    fakeMx()->unresolvable('instavel.app.br');
    Log::spy();

    expect(domainRuleFailure('ana@instavel.app.br'))->toBeNull();

    Log::shouldHaveReceived('warning')->once();
});

it('não opina sobre endereço sem domínio reconhecível, mesmo com o resolvedor recusando tudo', function (): void {
    fakeMx()->defaultTo(false);

    expect(domainRuleFailure('nao-e-email'))->toBeNull();
});

it('recusa domínio reservado por RFC nomeando-o na mensagem, sem consultar o resolvedor de MX', function (): void {
    app()->instance(MxResolverInterface::class, new ExplodingMxResolver);

    expect(domainRuleFailure('contato@sub.example.com'))
        ->toBe('O domínio sub.example.com é reservado por padrão e não recebe e-mail. Use um endereço real.');
});

it('não opina e não consulta o resolvedor de MX quando o valor não é string', function (mixed $value): void {
    app()->instance(MxResolverInterface::class, new ExplodingMxResolver);

    $message = null;

    (new DeliverableEmailDomain)->validate('email', $value, function (string $error) use (&$message): void {
        $message = $error;
    });

    expect($message)->toBeNull();
})->with([
    'inteiro' => [42],
    'nulo' => [null],
    'array' => [['ana@luxclin.app.br']],
    'objeto convertível para um e-mail com domínio real' => [
        new class
        {
            public function __toString(): string
            {
                return 'ana@luxclin.app.br';
            }
        },
    ],
]);
