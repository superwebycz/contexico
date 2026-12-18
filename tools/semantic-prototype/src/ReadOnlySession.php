<?php

namespace SemanticPrototype;

use PDO;

/**
 * Every statement of the session runs in a READ ONLY transaction: a write to a table of the core fails in the
 * database itself (MariaDB error 1792), not only by convention.
 */
final class ReadOnlySession
{
    public static function enforce(PDO $pdo): void
    {
        $pdo->exec('SET SESSION TRANSACTION READ ONLY');
        $state = $pdo->query('SELECT @@session.tx_read_only');

        if ($state === false || (string) $state->fetchColumn() !== '1') {
            throw new \RuntimeException('The database session could not be switched to read only.');
        }
    }
}
