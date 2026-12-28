<?php

declare(strict_types=1);

namespace App\Bundles\pqr\Dto;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * Resultado de revisar las fechas de vencimiento de un rango.
 */
#[Exclude]
final readonly class PqrDeadlineReview
{
    /**
     * @param list<PqrDeadlineMismatch> $mismatches
     * @param array<string, string>     $errors   Número de radicado => mensaje
     * @param int                       $lastYear Último año al que llega algún vencimiento calculado
     */
    public function __construct(
        public int $evaluated,
        public array $mismatches,
        public array $errors,
        public int $lastYear,
    ) {
    }
}
