<?php

declare(strict_types=1);

namespace App\Http\Requests\Auth;

use Illuminate\Foundation\Http\FormRequest;

class BroadcastingAuthRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'socket_id' => ['required', 'string', 'regex:/\A\d+\.\d+\z/'],
            'channel_name' => ['required', 'string', 'regex:/\Aprivate-(?!encrypted-)\S+\z/'],
        ];
    }

    public function bodyParameters(): array
    {
        return [
            'socket_id' => [
                'description' => 'Identificador da conexão de WebSocket, entregue pelo servidor no handshake.',
                'example' => '123456.7890123',
            ],
            'channel_name' => [
                'description' => 'Canal privado a assinar, com o prefixo private-. Só o do próprio usuário é aceito.',
                'example' => 'private-users.9d2f1c7e-3b4a-4f5e-8a6b-1c2d3e4f5a6b',
            ],
        ];
    }

    public function messages(): array
    {
        return [
            'socket_id.required' => 'O identificador da conexão é obrigatório.',
            'socket_id.regex' => 'O identificador da conexão é inválido.',
            'channel_name.required' => 'O canal é obrigatório.',
            'channel_name.regex' => 'O canal informado é inválido.',
        ];
    }
}
