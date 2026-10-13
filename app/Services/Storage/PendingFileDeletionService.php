<?php

declare(strict_types=1);

namespace App\Services\Storage;

use App\DTOs\Storage\FileDeletionResult;
use App\Models\PendingFileDeletion;
use App\Repositories\Contracts\PendingFileDeletionRepositoryInterface;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

class PendingFileDeletionService
{
    private const RETRY_BATCH = 500;

    public function __construct(
        private readonly PendingFileDeletionRepositoryInterface $pending,
    ) {}

    /**
     * Chamado dentro da transação que apaga os registros dos arquivos.
     *
     * @param  list<array{disk: string, path: string}>  $files
     */
    public function schedule(array $files): void
    {
        $this->pending->add($files);
    }

    /**
     * Chamado depois do commit.
     *
     * @param  list<array{disk: string, path: string}>  $files
     * @param  array<string, string>  $context  Identifica a origem no log de falha.
     */
    public function deleteScheduled(array $files, array $context): FileDeletionResult
    {
        return $this->deleteEach(
            $files,
            'Arquivos apagados do banco não saíram do storage: ficam pendentes para a próxima rotina.',
            $context,
        );
    }

    public function retryPending(): FileDeletionResult
    {
        $files = $this->pending->nextBatch(self::RETRY_BATCH)
            ->map(fn (PendingFileDeletion $pending): array => ['disk' => $pending->disk, 'path' => $pending->path])
            ->all();

        return $this->deleteEach(
            $files,
            'Arquivos pendentes de eliminação continuam no storage depois de nova tentativa.',
            [],
        );
    }

    /**
     * @param  list<array{disk: string, path: string}>  $files
     * @param  array<string, string>  $context
     */
    private function deleteEach(array $files, string $failureMessage, array $context): FileDeletionResult
    {
        $failures = [];

        foreach ($files as $file) {
            $outcome = $this->delete($file['disk'], $file['path']);

            if ($outcome === true) {
                $this->pending->remove($file['disk'], $file['path']);

                continue;
            }

            $this->pending->recordFailedAttempt($file['disk'], $file['path'], now());
            $failures[] = [...$file, 'failure' => $outcome];
        }

        $this->reportFailures($failureMessage, $failures, $context);

        return new FileDeletionResult(count($files) - count($failures), count($failures));
    }

    /**
     * Arquivo que já não existe conta como apagado: é o estado que se queria.
     *
     * @return Throwable|bool verdadeiro quando o arquivo saiu; falso quando o disco recusou sem exceção
     */
    private function delete(string $disk, string $path): Throwable|bool
    {
        try {
            return Storage::disk($disk)->delete($path);
        } catch (Throwable $e) {
            return $e;
        }
    }

    /**
     * Uma linha por disco. Caminho de arquivo não identifica ninguém.
     *
     * @param  list<array{disk: string, path: string, failure: Throwable|false}>  $failures
     * @param  array<string, string>  $context
     */
    private function reportFailures(string $message, array $failures, array $context): void
    {
        foreach (collect($failures)->groupBy('disk') as $disk => $entries) {
            $exception = $entries->pluck('failure')->first(fn (Throwable|false $failure): bool => $failure instanceof Throwable);

            Log::error($message, array_filter([
                ...$context,
                'disk' => $disk,
                'paths' => $entries->pluck('path')->all(),
                'exception' => $exception,
            ]));
        }
    }
}
