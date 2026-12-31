<?php

declare(strict_types=1);

namespace App\Bundles\pqr\Resources\migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\BigIntType;
use Doctrine\DBAL\Types\Type;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;

/**
 * fk_funcionario pasa a BIGINT en pqr_history y pqr_notifications, el tipo de
 * funcionario.idfuncionario: con tipos distintos no se puede crear la llave foránea.
 *
 * El índice se elimina aquí y lo vuelve a crear Version20261230230100, junto con la llave: SQL
 * Server no permite cambiar el tipo de una columna indexada, y dentro de una misma migración
 * Doctrine no ve diferencia entre eliminar y recrear el mismo índice.
 */
final class Version20261230230000 extends AbstractMigration
{
    private const string COLUMN = 'fk_funcionario';

    // tabla => índice sobre fk_funcionario
    private const array INDEXES = [
        'pqr_history'       => 'ipqr_histfk_funcio',
        'pqr_notifications' => 'ipqr_notiffk_funcio',
    ];

    public function getDescription(): string
    {
        return 'PQR: fk_funcionario pasa a BIGINT en pqr_history y pqr_notifications';
    }

    public function up(Schema $schema): void
    {
        foreach (self::INDEXES as $tableName => $indexName) {
            $table = $schema->getTable($tableName);

            if ($table->getColumn(self::COLUMN)->getType() instanceof BigIntType) {
                continue;
            }

            if ($table->hasIndex($indexName)) {
                $table->dropIndex($indexName);
            }

            $table->modifyColumn(self::COLUMN, ['type' => Type::getType(Types::BIGINT)]);
        }
    }

    public function down(Schema $schema): void
    {
        foreach (self::INDEXES as $tableName => $indexName) {
            $table = $schema->getTable($tableName);
            $table->modifyColumn(self::COLUMN, ['type' => Type::getType(Types::INTEGER)]);

            if (!$table->hasIndex($indexName)) {
                $table->addIndex([self::COLUMN], $indexName);
            }
        }
    }
}
