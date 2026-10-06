<?php

declare(strict_types=1);

namespace Ci\Sharding;

use DOMDocument;
use InvalidArgumentException;
use RuntimeException;

// O paratest aceita um caminho só: a fatia e a seleção de testes afetados rodam com uma cópia da configuração
// base listando os arquivos delas, gravada ao lado da base para os caminhos relativos continuarem valendo.
final class ShardConfigWriter
{
    /**
     * @param  list<string>  $files
     */
    public function write(string $baseConfiguration, string $suiteName, array $files, string $output): void
    {
        if (realpath(dirname($output)) !== realpath(dirname($baseConfiguration))) {
            throw new InvalidArgumentException(
                "A configuração gerada precisa ficar no diretório de {$baseConfiguration}, não em {$output}.",
            );
        }

        $document = new DOMDocument;
        $document->preserveWhiteSpace = false;
        $document->formatOutput = true;

        if (! is_file($baseConfiguration) || ! $document->load($baseConfiguration)) {
            throw new RuntimeException("Configuração do PHPUnit ilegível: {$baseConfiguration}.");
        }

        $suites = $document->getElementsByTagName('testsuites')->item(0);

        if ($suites === null) {
            throw new RuntimeException("{$baseConfiguration} não declara <testsuites>.");
        }

        while ($suites->firstChild !== null) {
            $suites->removeChild($suites->firstChild);
        }

        $suite = $suites->appendChild($document->createElement('testsuite'));
        $suite->setAttribute('name', $suiteName);

        foreach ($files as $file) {
            $suite->appendChild($document->createElement('file'))->appendChild($document->createTextNode($file));
        }

        if (@$document->save($output) === false) {
            throw new RuntimeException("Não foi possível gravar {$output}.");
        }
    }
}
