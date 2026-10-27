<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

class ClientExportStorageException extends RuntimeException
{
    public static function fileNotWritten(): self
    {
        return new self('O arquivo da exportação não foi gravado no disco.');
    }
}
