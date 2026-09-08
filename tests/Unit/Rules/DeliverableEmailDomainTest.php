<?php

declare(strict_types=1);

use App\Rules\DeliverableEmailDomain;
use App\Services\Mail\Contracts\MxResolverInterface;
use Illuminate\Support\Facades\Log;
use Tests\Support\FakeMxResolver;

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
