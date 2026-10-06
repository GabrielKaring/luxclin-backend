<?php

declare(strict_types=1);

namespace Ci\Sharding;

use Ci\Support\TestClassFile;
use RuntimeException;

// O paratest intercala os processos num log só: a duração vai para a classe do último teste iniciado no
// mesmo flowId.
final class TeamCityLog
{
    private const MESSAGE = '/^##teamcity\[(testStarted|testFinished) (.*)\]$/';

    private const ATTRIBUTE = "/(\\w+)='((?:[^'|]|\\|.)*)'/";

    private const LOCATION_CLASS = '/::\\\\([^:]+)::/';

    /**
     * @return array<string, float>
     */
    public function secondsByFile(string $path): array
    {
        $lines = @file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);

        if ($lines === false) {
            throw new RuntimeException("Log TeamCity ilegível: {$path}.");
        }

        $fileByFlow = [];
        $seconds = [];

        foreach ($lines as $line) {
            if (preg_match(self::MESSAGE, $line, $message) !== 1) {
                continue;
            }

            $attributes = $this->attributes($message[2]);
            $flow = $attributes['flowId'] ?? '';

            if ($message[1] === 'testStarted') {
                $fileByFlow[$flow] = $this->fileOf($attributes['locationHint'] ?? '');

                continue;
            }

            $file = $fileByFlow[$flow] ?? null;

            if ($file !== null && isset($attributes['duration'])) {
                $seconds[$file] = ($seconds[$file] ?? 0.0) + (int) $attributes['duration'] / 1000;
            }
        }

        return $seconds;
    }

    /**
     * @return array<string, string>
     */
    private function attributes(string $body): array
    {
        preg_match_all(self::ATTRIBUTE, $body, $matches, PREG_SET_ORDER);

        $attributes = [];

        foreach ($matches as [, $name, $value]) {
            $attributes[$name] = (string) preg_replace('/\|(.)/', '$1', $value);
        }

        return $attributes;
    }

    private function fileOf(string $locationHint): ?string
    {
        if (preg_match(self::LOCATION_CLASS, $locationHint, $match) !== 1) {
            return null;
        }

        return TestClassFile::path($match[1]);
    }
}
