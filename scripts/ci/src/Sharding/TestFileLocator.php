<?php

declare(strict_types=1);

namespace Ci\Sharding;

use DOMDocument;
use DOMElement;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;

final readonly class TestFileLocator
{
    private const DEFAULT_SUFFIX = 'Test.php';

    public function __construct(private string $configuration) {}

    /**
     * @return list<string>
     */
    public function locate(): array
    {
        $root = dirname($this->configuration);
        $files = [];

        foreach ($this->suiteEntries() as $entry) {
            $path = trim($entry->textContent);

            if ($entry->tagName === 'file') {
                $files[] = $path;

                continue;
            }

            $suffix = $entry->getAttribute('suffix') ?: self::DEFAULT_SUFFIX;

            foreach ($this->filesUnder($root, $path, $suffix) as $file) {
                $files[] = $file;
            }
        }

        $files = array_values(array_unique($files));
        sort($files);

        return $files;
    }

    /**
     * @return list<DOMElement>
     */
    private function suiteEntries(): array
    {
        $document = new DOMDocument;

        if (! is_file($this->configuration) || ! $document->load($this->configuration)) {
            throw new RuntimeException("Configuração do PHPUnit ilegível: {$this->configuration}.");
        }

        $entries = [];

        foreach ($document->getElementsByTagName('testsuite') as $suite) {
            foreach ($suite->childNodes as $node) {
                if ($node instanceof DOMElement && in_array($node->tagName, ['directory', 'file'], true)) {
                    $entries[] = $node;
                }
            }
        }

        return $entries;
    }

    /**
     * @return list<string>
     */
    private function filesUnder(string $root, string $directory, string $suffix): array
    {
        $absolute = $root.'/'.$directory;

        if (! is_dir($absolute)) {
            throw new RuntimeException("Diretório de testes inexistente: {$directory}.");
        }

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($absolute, FilesystemIterator::SKIP_DOTS),
        );

        $files = [];

        /** @var SplFileInfo $file */
        foreach ($iterator as $file) {
            if ($file->isFile() && str_ends_with($file->getFilename(), $suffix)) {
                $files[] = $directory.substr($file->getPathname(), strlen($absolute));
            }
        }

        return $files;
    }
}
