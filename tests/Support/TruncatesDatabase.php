<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Foundation\Testing\RefreshDatabaseState;

/**
 * `DatabaseTruncation` que devolve o banco à semente na entrada e na saída. O catálogo de permissões é
 * semeado uma vez por processo, e o teste de `RefreshDatabase` que vier depois conta com ele intacto.
 */
trait TruncatesDatabase
{
    use DatabaseTruncation {
        truncateDatabaseTables as baseTruncateDatabaseTables;
        truncateTablesForConnection as baseTruncateTablesForConnection;
    }

    protected function truncateDatabaseTables(): void
    {
        if (! RefreshDatabaseState::$migrated) {
            $this->baseTruncateDatabaseTables();

            return;
        }

        $this->resetDatabaseToSeed();
    }

    /** Transação que o teste deixou aberta morreria com a conexão e levaria a limpeza junto. */
    protected function tearDownTruncatesDatabase(): void
    {
        foreach ($this->connectionsToTruncate() as $name) {
            $connection = $this->app->make('db')->connection($name);

            while ($connection->transactionLevel() > 0) {
                $connection->rollBack();
            }
        }

        $this->resetDatabaseToSeed();
    }

    protected function truncateTablesForConnection(ConnectionInterface $connection, ?string $name): void
    {
        if (! TestShortcuts::enabled('truncation')) {
            $this->baseTruncateTablesForConnection($connection, $name);

            return;
        }

        $exceptTables = $this->exceptTables($connection, $name);
        $candidates = array_values(array_filter(
            $this->getAllTablesForConnection($connection, $name),
            fn (array $table): bool => ! $this->tableExistsIn($table, $exceptTables),
        ));

        if ($candidates === []) {
            return;
        }

        $grammar = $connection->getQueryGrammar();
        $probes = array_map(
            fn (array $table): string => sprintf(
                'select %s as name where exists (select 1 from %s)',
                $connection->getPdo()->quote($table['schema_qualified_name']),
                $grammar->wrapTable($table['schema_qualified_name']),
            ),
            $candidates,
        );

        $written = array_column($connection->select(implode(' union all ', $probes)), 'name');

        if ($written === []) {
            return;
        }

        $connection->statement(sprintf(
            'truncate table %s restart identity cascade',
            implode(', ', array_map(fn (string $table): string => $grammar->wrapTable($table), $written)),
        ));
    }

    private function resetDatabaseToSeed(): void
    {
        $this->truncateTablesForAllConnections();
        $this->seed($this->seeder());
    }
}
