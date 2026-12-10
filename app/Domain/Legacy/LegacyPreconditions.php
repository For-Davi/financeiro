<?php

namespace App\Domain\Legacy;

use Illuminate\Database\Connection;

/**
 * Travas que o importador ({@see LegacyImporter}) e o conciliador ({@see LegacyReconciler}) têm em
 * comum. A do "mesmo banco" vale para os dois: comparar o banco novo com ele mesmo sempre "fecha",
 * e isso daria uma falsa garantia.
 */
final class LegacyPreconditions
{
    /**
     * @throws LegacyImportException se a conexão do legado aponta para o mesmo banco do projeto novo
     */
    public static function assertSeparate(Connection $legacy, Connection $target): void
    {
        $identify = fn (Connection $c): array => [
            $c->getConfig('host'), $c->getConfig('port'), $c->getDatabaseName(), $c->getTablePrefix(),
        ];

        if ($identify($legacy) === $identify($target)) {
            throw new LegacyImportException(
                'A conexão "legacy" aponta para o mesmo banco do projeto novo. Confira LEGACY_DB_DATABASE no .env.'
            );
        }
    }

    /**
     * @throws LegacyImportException se faltar alguma das 5 tabelas no banco legado
     */
    public static function assertTablesExist(Connection $legacy): void
    {
        $schema = $legacy->getSchemaBuilder();
        $missing = array_values(array_filter(LegacyImporter::TABLES, fn (string $t): bool => ! $schema->hasTable($t)));

        if ($missing !== []) {
            throw new LegacyImportException(sprintf(
                'O banco legado ("%s") não tem a(s) tabela(s): %s. O dump foi restaurado (F1-04)?',
                $legacy->getDatabaseName(),
                implode(', ', $missing),
            ));
        }
    }
}
