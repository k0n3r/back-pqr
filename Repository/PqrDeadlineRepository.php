<?php

declare(strict_types=1);

namespace App\Bundles\pqr\Repository;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use Saia\models\documento\Documento;

/**
 * Consultas DBAL para revisar las fechas de vencimiento de las PQR ya radicadas (`ft_pqr` no tiene Entity).
 */
final readonly class PqrDeadlineRepository
{
    public function __construct(
        private Connection $connection,
    ) {
    }

    /**
     * PQR radicadas en [desde, hasta) que tienen fecha de vencimiento.
     *
     * Las de radicación rápida que siguen sin completar no la tienen todavía, por eso no aparecen.
     *
     * @return list<array{ft_id: int|string, document_number: string, radicated_at: string, created_at: string|null, due_date: string}>
     */
    public function findWithDeadlineRadicatedBetween(DateTimeImmutable $from, DateTimeImmutable $until): array
    {
        return $this->connection->createQueryBuilder()
            ->select(
                'ft.idft_pqr AS ft_id',
                'd.numero AS document_number',
                'd.fecha AS radicated_at',
                'd.fecha_creacion AS created_at',
                'ft.sys_fecha_vencimiento AS due_date',
            )
            ->from('ft_pqr', 'ft')
            ->innerJoin('ft', 'documento', 'd', 'ft.documento_iddocumento = d.iddocumento')
            ->where('d.estado = :approved')
            ->andWhere('d.fecha >= :from')
            ->andWhere('d.fecha < :until')
            ->andWhere('ft.sys_fecha_vencimiento IS NOT NULL')
            ->orderBy('d.fecha', 'ASC')
            ->addOrderBy('ft.idft_pqr', 'ASC')
            ->setParameter('approved', Documento::APROBADO)
            ->setParameter('from', $from, Types::DATETIME_IMMUTABLE)
            ->setParameter('until', $until, Types::DATETIME_IMMUTABLE)
            ->executeQuery()
            ->fetchAllAssociative();
    }
}
