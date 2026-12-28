<?php

declare(strict_types=1);

namespace App\Bundles\pqr\Dto;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * PQR cuya fecha de vencimiento guardada no coincide con la que da el cálculo actual. Fechas en `Y-m-d`.
 */
#[Exclude]
final readonly class PqrDeadlineMismatch
{
    /**
     * @param string|null $reviewReason Motivo por el que la diferencia puede no deberse a los días no
     *                                  hábiles; null si se puede corregir sin revisarla.
     */
    public function __construct(
        public int $ftId,
        public string $documentNumber,
        public string $type,
        public string $status,
        public string $radicatedAt,
        public string $currentDueDate,
        public string $correctDueDate,
        public ?string $reviewReason,
    ) {
    }

    public function needsReview(): bool
    {
        return $this->reviewReason !== null;
    }
}
