<?php

declare(strict_types=1);

namespace Ci\Sharding;

use Ci\Support\TestClassFile;
use Generator;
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
        $seconds = [];

        foreach ($this->finishedTests($path) as [$file, $duration]) {
            $seconds[$file] = ($seconds[$file] ?? 0.0) + $duration;
        }

        return $seconds;
    }

    /**
     * @return array<string, int>
     */
    public function testsByFile(string $path): array
    {
        $tests = [];

        foreach ($this->finishedTests($path) as [$file]) {
            $tests[$file] = ($tests[$file] ?? 0) + 1;
        }

        return $tests;
    }

    /**
     * @return list<string>
     */
    public function filesStarted(string $path): array
    {
        $files = [];

        foreach ($this->messages($path) as [$type, $attributes]) {
            $file = $type === 'testStarted' ? $this->fileOf($attributes['locationHint'] ?? '') : null;

            if ($file !== null) {
                $files[$file] = true;
            }
        }

        return array_keys($files);
    }

    /**
     * @return Generator<int, array{string, float}>
     */
    private function finishedTests(string $path): Generator
    {
        $fileByFlow = [];

        foreach ($this->messages($path) as [$type, $attributes]) {
            $flow = $attributes['flowId'] ?? '';

            if ($type === 'testStarted') {
                $fileByFlow[$flow] = $this->fileOf($attributes['locationHint'] ?? '');

                continue;
            }

            $file = $fileByFlow[$flow] ?? null;

            if ($file !== null && isset($attributes['duration'])) {
                yield [$file, (int) $attributes['duration'] / 1000];
            }
        }
    }

    /**
     * @return Generator<int, array{string, array<string, string>}>
     */
    private function messages(string $path): Generator
    {
        $lines = @file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);

        if ($lines === false) {
            throw new RuntimeException("Log TeamCity ilegível: {$path}.");
        }

        foreach ($lines as $line) {
            if (preg_match(self::MESSAGE, $line, $message) === 1) {
                yield [$message[1], $this->attributes($message[2])];
            }
        }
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
