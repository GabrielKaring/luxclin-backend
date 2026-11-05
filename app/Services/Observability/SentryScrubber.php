<?php

declare(strict_types=1);

namespace App\Services\Observability;

use Sentry\Breadcrumb;
use Sentry\Event;
use Sentry\Logs\Log;
use Sentry\Stacktrace;
use Sentry\UserDataBag;

final class SentryScrubber
{
    private const SDK_ATTRIBUTES = [
        'sentry.environment',
        'sentry.origin',
        'sentry.release',
        'sentry.sdk.name',
        'sentry.sdk.version',
        'sentry.trace.parent_span_id',
        'server.address',
    ];

    public static function scrubEvent(Event $event): Event
    {
        $event->setRequest(self::scrubRequest($event->getRequest()));
        $event->setExtra(PiiScrubber::values($event->getExtra()));
        $event->setTags(PiiScrubber::tags($event->getTags()));
        $event->setBreadcrumb(array_map(self::scrubBreadcrumb(...), $event->getBreadcrumbs()));

        foreach ($event->getSpans() as $span) {
            $span->setDescription(PiiScrubber::nullableText($span->getDescription()));
            $span->setData(PiiScrubber::values($span->getData()));
            $span->setTags(PiiScrubber::tags($span->getTags()));
        }

        foreach ($event->getExceptions() as $exception) {
            $exception->setValue(PiiScrubber::text($exception->getValue()));
            self::scrubFrames($exception->getStacktrace());
        }

        self::scrubFrames($event->getStacktrace());

        foreach ($event->getContexts() as $name => $data) {
            $event->setContext($name, PiiScrubber::values($data));
        }

        $message = $event->getMessage();

        if ($message !== null) {
            $event->setMessage(
                PiiScrubber::text($message),
                PiiScrubber::values($event->getMessageParams()),
                PiiScrubber::nullableText($event->getMessageFormatted()),
            );
        }

        $user = $event->getUser();

        if ($user !== null) {
            $event->setUser(new UserDataBag($user->getId()));
        }

        return $event;
    }

    public static function scrubBreadcrumb(Breadcrumb $breadcrumb): Breadcrumb
    {
        foreach ($breadcrumb->getMetadata() as $key => $value) {
            $breadcrumb = $breadcrumb->withMetadata($key, PiiScrubber::value($key, $value));
        }

        $message = $breadcrumb->getMessage();

        return $message === null ? $breadcrumb : $breadcrumb->withMessage(PiiScrubber::text($message));
    }

    public static function scrubLog(Log $log): Log
    {
        $log->setBody(PiiScrubber::text($log->getBody()));

        foreach ($log->attributes()->all() as $key => $attribute) {
            if (in_array($key, self::SDK_ATTRIBUTES, true)) {
                continue;
            }

            $log->setAttribute($key, self::scrubAttribute($key, $attribute->getValue()));
        }

        return $log;
    }

    private static function scrubFrames(?Stacktrace $stacktrace): void
    {
        foreach ($stacktrace?->getFrames() ?? [] as $frame) {
            $frame->setVars([]);
        }
    }

    private static function scrubAttribute(string $key, mixed $value): mixed
    {
        $decoded = is_string($value) ? json_decode($value, true) : null;

        if (! is_array($decoded)) {
            return PiiScrubber::value($key, $value);
        }

        $scrubbed = PiiScrubber::value($key, $decoded);

        if (! is_array($scrubbed)) {
            return $scrubbed;
        }

        return json_encode($scrubbed, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: PiiScrubber::REDACTED;
    }

    /**
     * @param  array<string, mixed>  $request
     * @return array<string, mixed>
     */
    private static function scrubRequest(array $request): array
    {
        unset($request['cookies'], $request['env']);

        if (isset($request['headers']) && is_array($request['headers'])) {
            $request['headers'] = PiiScrubber::values($request['headers']);
        }

        foreach (['url', 'query_string'] as $key) {
            if (isset($request[$key]) && is_string($request[$key])) {
                $request[$key] = PiiScrubber::urlPart($request[$key]);
            }
        }

        if (isset($request['data'])) {
            $request['data'] = PiiScrubber::body($request['data']);
        }

        return $request;
    }
}
