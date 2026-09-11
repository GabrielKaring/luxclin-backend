<?php

declare(strict_types=1);

use App\Models\User;
use App\Services\Observability\SentryScrubber;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Sentry\Event;
use Sentry\ExceptionDataBag;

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
