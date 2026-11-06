<?php

declare(strict_types=1);

use App\Services\Observability\SentryScrubber;
use Sentry\Event;
use Sentry\ExceptionDataBag;
use Sentry\Frame;
use Sentry\Stacktrace;

const FRAME_ARGUMENT_VALUES = ['Mariana Teixeira', 'Alergia a lidocaina', '11987654321'];

function frameCarryingPatientArguments(): Frame
{
    return new Frame('App\\Services\\Client\\ClientService::create', 'ClientService.php', 42, vars: [
        'bindings' => FRAME_ARGUMENT_VALUES,
        0 => 'Mariana Teixeira',
        1 => 'Alergia a lidocaina',
        'contato' => '11987654321',
    ]);
}

function expectFrameWithoutArgumentValues(Frame $frame): void
{
    $vars = json_encode($frame->getVars(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

    foreach (FRAME_ARGUMENT_VALUES as $value) {
        expect($vars)->not->toContain($value);
    }
}

it('não deixa sair nenhum valor de argumento de um frame da exceção, mesmo sem padrão reconhecível e sob chave inocente ou posicional', function (): void {
    $event = Event::createEvent()->setExceptions([
        new ExceptionDataBag(new RuntimeException('falha ao cadastrar'), new Stacktrace([frameCarryingPatientArguments()])),
    ]);

    expectFrameWithoutArgumentValues(SentryScrubber::scrubEvent($event)->getExceptions()[0]->getStacktrace()->getFrames()[0]);
});

it('não deixa sair nenhum valor de argumento de um frame do stack trace anexado ao próprio evento', function (): void {
    $event = Event::createEvent()->setMessage('cadastro lento')->setStacktrace(new Stacktrace([frameCarryingPatientArguments()]));

    expectFrameWithoutArgumentValues(SentryScrubber::scrubEvent($event)->getStacktrace()->getFrames()[0]);
});
