<?php

declare(strict_types=1);

namespace App\DTOs\Client;

use App\Enums\ClientImportField;

readonly class ClientImportProblem
{
    public function __construct(
        public string $message,
        public ?int $column = null,
        public ?string $header = null,
        public ?ClientImportField $field = null,
        public ?string $value = null,
    ) {}

    /**
     * @return array{column: ?int, header: ?string, field: ?string, value: ?string, message: string}
     */
    public function toArray(): array
    {
        return [
            'column' => $this->column,
            'header' => $this->header,
            'field' => $this->field?->value,
            'value' => $this->value,
            'message' => $this->message,
        ];
    }
}
