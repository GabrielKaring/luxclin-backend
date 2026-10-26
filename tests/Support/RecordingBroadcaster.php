<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Broadcasting\Broadcasters\Broadcaster;
use Illuminate\Support\Arr;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/** Grava o que o Pusher/Reverb publicaria, sem servidor; tira o `socket` do payload como o PusherBroadcaster. Não autoriza canal nem falha na entrega. */
final class RecordingBroadcaster extends Broadcaster
{
    /** @var list<array{channels: list<string>, event: string, payload: array<string, mixed>}> */
    public array $published = [];

    public function auth($request): never
    {
        throw new AccessDeniedHttpException;
    }

    public function validAuthenticationResponse($request, $result): never
    {
        throw new AccessDeniedHttpException;
    }

    public function broadcast(array $channels, $event, array $payload = []): void
    {
        Arr::pull($payload, 'socket');

        $this->published[] = [
            'channels' => $this->formatChannels($channels),
            'event' => $event,
            'payload' => $payload,
        ];
    }
}
