<?php

declare(strict_types=1);

use App\Models\User;
use App\Services\Observability\SentryScrubber;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Sentry\Event;
use Sentry\ExceptionDataBag;
use Sentry\Frame;
use Sentry\Stacktrace;

uses(RefreshDatabase::class);

it('redige o DETAIL de uma violação real de constraint no Postgres preservando o SQLSTATE e o nome da constraint, sem deixar passar o SQL interpolado', function (): void {
    $duplicatedEmail = 'duplicado@exemplo.com';

    User::factory()->create(['email' => $duplicatedEmail]);

    try {
        User::factory()->create(['email' => $duplicatedEmail]);

        $this->fail('esperava uma QueryException por violação de unicidade de e-mail.');
    } catch (QueryException $exception) {
        $event = Event::createEvent()->setExceptions([new ExceptionDataBag($exception)]);

        $scrubbedMessage = SentryScrubber::scrubEvent($event)->getExceptions()[0]->getValue();

        expect($scrubbedMessage)
            ->toContain('SQLSTATE[23505]')
            ->toContain('users_email_unique')
            ->toContain('DETAIL: [filtrado]')
            ->not->toContain($duplicatedEmail)
            ->not->toContain(', SQL: insert');
    }
});

it('filtra o cpf e o e-mail que os argumentos de um frame carregam no evento de uma violação real de constraint', function (): void {
    $email = 'paciente.repetida@exemplo.com';
    $cpf = '123.456.789-09';

    User::factory()->create(['email' => $email]);

    try {
        User::factory()->create(['email' => $email, 'cpf' => $cpf]);

        $this->fail('esperava uma QueryException por violação de unicidade de e-mail.');
    } catch (QueryException $exception) {
        $frame = new Frame('Illuminate\Database\Connection::runQueryCallback', 'Connection.php', 425, vars: [
            'query' => 'insert into "users" ("email", "cpf") values (?, ?)',
            'bindings' => [$email, $cpf],
        ]);
        $event = Event::createEvent()->setExceptions([new ExceptionDataBag($exception, new Stacktrace([$frame]))]);

        $vars = SentryScrubber::scrubEvent($event)->getExceptions()[0]->getStacktrace()->getFrames()[0]->getVars();

        expect(json_encode($vars, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE))
            ->not->toContain($email)
            ->not->toContain($cpf)
            ->toContain('insert into');
    }
});
