<?php

declare(strict_types=1);

namespace App\Repositories\Contracts;

use App\Enums\BounceClassification;
use App\Models\UndeliverableAddress;
use Illuminate\Support\Carbon;

interface UndeliverableAddressRepositoryInterface
{
    /**
     * Registro que bloqueia o endereço neste instante, ou nulo. Devolve o
     * registro, e não um booleano, porque a classificação e o prazo são o que
     * distingue caixa morta de caixa cheia na hora de registrar a recusa.
     */
    public function blocking(string $address): ?UndeliverableAddress;

    /**
     * Registro do endereço, bloqueando ou não. Quem decide precedência entre
     * classificações precisa ver o prazo vencido também.
     *
     * O flag `lock` emite `SELECT ... FOR UPDATE`, no mesmo desenho do
     * `hasOverlap` do agendamento: fecha a janela entre ler e escrever quando
     * dois eventos do provedor chegam para o mesmo endereço em rajada.
     */
    public function find(string $address, bool $lock = false): ?UndeliverableAddress;

    /**
     * Grava ou atualiza o bloqueio do endereço. A busca é pela forma canônica,
     * e não pelo valor recebido: sem isso `Joao@x.com` não encontra
     * `joao@x.com` e a escrita bate no índice único.
     */
    public function record(
        string $address,
        BounceClassification $classification,
        ?Carbon $blockedUntil,
    ): UndeliverableAddress;
}
