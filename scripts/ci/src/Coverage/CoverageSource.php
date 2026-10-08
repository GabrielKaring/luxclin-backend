<?php

declare(strict_types=1);

namespace Ci\Coverage;

use DOMDocument;
use DOMElement;
use DOMXPath;
use RuntimeException;

// Os caminhos do <source><include> são relativos ao diretório do phpunit xml, que é a raiz do repositório.
final readonly class CoverageSource
{
    private const DEFAULT_SUFFIX = '.php';

    /**
     * @param  list<array{path: string, suffix: string}>  $directories
     * @param  list<string>  $files
     */
    private function __construct(
        public string $configuration,
        private string $root,
        private array $directories,
        private array $files,
    ) {}

    public static function fromConfiguration(string $configuration): self
    {
        $document = new DOMDocument;

        if (! is_file($configuration) || ! $document->load($configuration)) {
            throw new RuntimeException("Configuração do PHPUnit ilegível: {$configuration}.");
        }

        $directories = [];
        $files = [];

        $entries = (new DOMXPath($document))->query('/phpunit/source/include/directory | /phpunit/source/include/file');

        /** @var DOMElement $entry */
        foreach ($entries as $entry) {
            $path = self::normalize($entry->textContent);

            if ($entry->tagName === 'file') {
                $files[] = $path;

                continue;
            }

            $directories[] = ['path' => $path, 'suffix' => $entry->getAttribute('suffix') ?: self::DEFAULT_SUFFIX];
        }

        if ($directories === [] && $files === []) {
            throw new RuntimeException("Configuração do PHPUnit sem <source><include>: {$configuration}.");
        }

        return new self($configuration, dirname((string) realpath($configuration)), $directories, $files);
    }

    public function includes(string $absolutePath): bool
    {
        $relative = $this->relativePath($absolutePath);

        if ($relative === null) {
            return false;
        }

        if (in_array($relative, $this->files, true)) {
            return true;
        }

        foreach ($this->directories as $directory) {
            if ($this->isUnder($relative, $directory)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<string>  $reportedPaths  caminhos absolutos que o relatório trouxe
     * @return list<string>
     */
    public function entriesMissingFrom(array $reportedPaths): array
    {
        $reported = array_values(array_filter(
            array_map($this->relativePath(...), $reportedPaths),
            fn (?string $relative): bool => $relative !== null,
        ));
        $missing = array_values(array_diff($this->files, $reported));

        foreach ($this->directories as $directory) {
            $found = array_filter($reported, fn (string $relative): bool => $this->isUnder($relative, $directory));

            if ($found === []) {
                $missing[] = $directory['path'].'/';
            }
        }

        return $missing;
    }

    private function relativePath(string $absolutePath): ?string
    {
        $prefix = $this->root.'/';

        return str_starts_with($absolutePath, $prefix) ? substr($absolutePath, strlen($prefix)) : null;
    }

    /**
     * @param  array{path: string, suffix: string}  $directory
     */
    private function isUnder(string $relative, array $directory): bool
    {
        return str_starts_with($relative, $directory['path'].'/') && str_ends_with($relative, $directory['suffix']);
    }

    private static function normalize(string $path): string
    {
        $path = trim($path);

        if (str_starts_with($path, './')) {
            $path = substr($path, 2);
        }

        return rtrim($path, '/');
    }
}
