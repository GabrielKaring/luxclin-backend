<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

class ClientImportStorageException extends RuntimeException
{
    public static function sourceNotWritten(): self
    {
        return new self('O arquivo da importação não foi gravado no disco.');
    }

    public static function sourceNotFound(): self
    {
        return new self('O arquivo da importação não está no disco.');
    }

    public static function reportNotWritten(): self
    {
        return new self('O relatório da importação não foi gravado no disco.');
    }
}
