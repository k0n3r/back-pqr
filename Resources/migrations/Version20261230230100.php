<?php

declare(strict_types=1);

namespace App\Bundles\pqr\Resources\migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Índice y llave foránea de fk_funcionario hacia funcionario en pqr_history y pqr_notifications,
 * con la columna ya en BIGINT (Version20261230230000).
 *
 * Si una tabla tiene registros de un funcionario que ya no existe, solo se crea su índice y se
 * avisa: no se borra historial para poder crear la llave.
 */
final class Version20261230230100 extends AbstractMigration
{
    private const string COLUMN = 'fk_funcionario';

    // tabla => [índice, llave foránea]
    private const array CONSTRAINTS = [
        'pqr_history'       => ['ipqr_histfk_funcio', 'fk_pqr_history_user'],
        'pqr_notifications' => ['ipqr_notiffk_funcio', 'fk_pqr_notifications_user'],
    ];

    public function getDescription(): string
    {
        return 'PQR: llave foránea de fk_funcionario en pqr_history y pqr_notifications';
    }

    public function up(Schema $schema): void
    {
        foreach (self::CONSTRAINTS as $tableName => [$indexName, $foreignKeyName]) {
            $table = $schema->getTable($tableName);

            if (!$table->hasIndex($indexName)) {
                $table->addIndex([self::COLUMN], $indexName);
            }

            if ($this->hasUserForeignKey($schema, $tableName)) {
                continue;
            }

            $orphans = $this->countOrphans($tableName);
            $this->warnIf(
                $orphans > 0,
                "$tableName: $orphans registros apuntan a un funcionario que no existe; no se crea la llave foránea"
            );

            if ($orphans === 0) {
                $table->addForeignKeyConstraint(
                    'funcionario',
                    [self::COLUMN],
                    ['idfuncionario'],
                    [],
                    $foreignKeyName
                );
            }
        }
    }

    public function down(Schema $schema): void
    {
        foreach (self::CONSTRAINTS as $tableName => [$indexName, $foreignKeyName]) {
            $table = $schema->getTable($tableName);

            if ($table->hasForeignKey($foreignKeyName)) {
                $table->removeForeignKey($foreignKeyName);
            }

            // Version20261230230000 cambia el tipo de la columna en su down(): necesita el índice eliminado
            if ($table->hasIndex($indexName)) {
                $table->dropIndex($indexName);
            }
        }
    }

    private function hasUserForeignKey(Schema $schema, string $tableName): bool
    {
        foreach ($schema->getTable($tableName)->getForeignKeys() as $foreignKey) {
            if (array_map(strtolower(...), $foreignKey->getUnquotedLocalColumns()) === [self::COLUMN]) {
                return true;
            }
        }

        return false;
    }

    private function countOrphans(string $tableName): int
    {
        return (int) $this->connection->createQueryBuilder()
            ->select('COUNT(*)')
            ->from($tableName, 't')
            ->leftJoin('t', 'funcionario', 'f', 'f.idfuncionario = t.' . self::COLUMN)
            ->where('f.idfuncionario IS NULL')
            ->executeQuery()
            ->fetchOne();
    }
}
