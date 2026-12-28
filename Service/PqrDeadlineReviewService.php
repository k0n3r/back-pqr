<?php

declare(strict_types=1);

namespace App\Bundles\pqr\Service;

use App\Bundles\pqr\Dto\PqrDeadlineMismatch;
use App\Bundles\pqr\Dto\PqrDeadlineReview;
use App\Bundles\pqr\Entity\PqrFormField;
use App\Bundles\pqr\Entity\PqrHistory;
use App\Bundles\pqr\formatos\pqr\FtPqr;
use App\Bundles\pqr\helpers\UtilitiesPqr;
use App\Bundles\pqr\Repository\PqrDeadlineRepository;
use App\Bundles\pqr\Repository\PqrHistoryRepository;
use App\Entity\Festivo;
use App\Repository\FestivoRepository;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Saia\controllers\DateController;
use Throwable;

/**
 * Encuentra y corrige las PQR cuyo vencimiento se calculó con los días no hábiles sin configurar.
 */
final readonly class PqrDeadlineReviewService
{
    private const string DATE_FORMAT = 'Y-m-d';

    /** Texto que deja FtPqrService::updateType() al cambiar el vencimiento desde la pantalla. */
    private const string EDITED_DEADLINE_TEXT = 'fecha de vencimiento de';

    public function __construct(
        private PqrDeadlineRepository $deadlineRepository,
        private PqrHistoryRepository $historyRepository,
        private FestivoRepository $festivoRepository,
        private Connection $connection,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * Compara el vencimiento guardado con el que da el cálculo actual. No modifica ninguna PQR.
     *
     * @param DateTimeImmutable $from Primer día de radicación, incluido
     * @param DateTimeImmutable $to   Último día de radicación, incluido
     */
    public function review(DateTimeImmutable $from, DateTimeImmutable $to): PqrDeadlineReview
    {
        $rows       = $this->deadlineRepository->findWithDeadlineRadicatedBetween(
            $from->setTime(0, 0),
            $to->setTime(0, 0)->modify('+1 day'),
        );
        $mismatches = [];
        $errors     = [];
        $lastYear   = (int)$to->format('Y');

        foreach ($rows as $row) {
            try {
                $FtPqr    = UtilitiesPqr::getInstanceForFtId((int)$row['ft_id']);
                $correct  = $this->calculateDueDate($FtPqr);
                $current  = $this->toDay($row['due_date']);
                $lastYear = max($lastYear, (int)substr($correct, 0, 4));

                if ($correct === $current) {
                    continue;
                }

                $mismatches[] = new PqrDeadlineMismatch(
                    ftId: (int)$row['ft_id'],
                    documentNumber: (string)$row['document_number'],
                    type: (string)$FtPqr->getFieldValue(PqrFormField::FIELD_NAME_SYS_TIPO),
                    status: (string)$FtPqr->sys_estado,
                    radicatedAt: $this->toDay($row['radicated_at']),
                    currentDueDate: $current,
                    correctDueDate: $correct,
                    reviewReason: $this->getReviewReason($row, $current, $correct),
                );
            } catch (Throwable $th) {
                $errors[(string)$row['document_number']] = $th->getMessage();
                $this->logger->error($th->getMessage(), ['exception' => $th, 'idft' => $row['ft_id']]);
            }
        }

        return new PqrDeadlineReview(count($rows), $mismatches, $errors, $lastYear);
    }

    /**
     * Guarda el vencimiento correcto de la PQR y todo lo que depende de él.
     */
    public function correct(PqrDeadlineMismatch $mismatch): void
    {
        $this->connection->beginTransaction();
        try {
            $FtPqr = UtilitiesPqr::getInstanceForFtId($mismatch->ftId);
            if ($this->toDay((string)$FtPqr->sys_fecha_vencimiento) !== $mismatch->currentDueDate) {
                throw new RuntimeException('The due date changed after the review');
            }

            $FtPqr->getService()->recalculateExpirationDate();

            // Se vuelve a leer de la BD: solo se confirma la fecha que se mostró al revisar
            $saved = UtilitiesPqr::getInstanceForFtId($mismatch->ftId);
            if ($this->toDay((string)$saved->sys_fecha_vencimiento) !== $mismatch->correctDueDate) {
                throw new RuntimeException('The calculated due date changed after the review');
            }
            $this->connection->commit();
        } catch (Throwable $th) {
            $this->connection->rollBack();
            $this->logger->error($th->getMessage(), ['exception' => $th, 'idft' => $mismatch->ftId]);

            throw $th;
        }
    }

    /**
     * Días no hábiles activos por año. Se leen sin caché: la revisión suele hacerse justo después de
     * configurarlos.
     *
     * @return array<int, array{total: int, sundays: int, calendarSundays: int, saturdays: int, calendarSaturdays: int, duplicates: int}>
     */
    public function summarizeNonWorkingDays(int $firstYear, int $lastYear): array
    {
        $dates = array_map(
            static fn (Festivo $festivo): string => $festivo->getFechaInicial()->format(self::DATE_FORMAT),
            $this->festivoRepository->findBy(['estado' => Festivo::ESTADO_ACTIVO]),
        );

        $summary = [];
        foreach (range($firstYear, $lastYear) as $year) {
            $all    = array_filter($dates, static fn (string $date): bool => str_starts_with($date, $year.'-'));
            $unique = array_unique($all);

            $summary[$year] = [
                'total'             => count($unique),
                'sundays'           => $this->countWeekday($unique, 7),
                'calendarSundays'   => $this->countWeekday($this->getCalendarDates($year), 7),
                'saturdays'         => $this->countWeekday($unique, 6),
                'calendarSaturdays' => $this->countWeekday($this->getCalendarDates($year), 6),
                'duplicates'        => count($all) - count($unique),
            ];
        }

        return $summary;
    }

    /**
     * El cálculo deja un registro en el historial cuando el tipo no tiene días configurados; se revierte
     * para que la revisión no escriba nada, también si el cliente personalizó el servicio.
     */
    private function calculateDueDate(FtPqr $FtPqr): string
    {
        $this->connection->beginTransaction();
        try {
            return $FtPqr->getService()->getDateForType(true)->format(self::DATE_FORMAT);
        } finally {
            $this->connection->rollBack();
        }
    }

    /**
     * Los días no hábiles sin configurar solo pueden dejar un vencimiento más corto. Cualquier otra
     * diferencia tiene otra causa y corregirla sola podría borrar una decisión de la entidad.
     *
     * @param array<string, mixed> $row
     */
    private function getReviewReason(array $row, string $current, string $correct): ?string
    {
        foreach ($this->historyRepository->findByIdft((int)$row['ft_id']) as $history) {
            if ($history->getTipo() === PqrHistory::TIPO_CAMBIO_ESTADO &&
                str_contains($history->getDescripcion(), self::EDITED_DEADLINE_TEXT)
            ) {
                return 'Vencimiento cambiado desde la pantalla';
            }
        }

        if ($correct < $current) {
            return 'Quedaría con menos plazo';
        }

        if ($row['created_at'] && $this->toDay($row['created_at']) !== $this->toDay($row['radicated_at'])) {
            return 'Creada y radicada en días distintos';
        }

        return null;
    }

    private function toDay(string $databaseDate): string
    {
        return DateController::getDateTimeFromDataBase($databaseDate)->format(self::DATE_FORMAT);
    }

    /**
     * @param string[] $dates
     */
    private function countWeekday(array $dates, int $isoWeekday): int
    {
        return count(array_filter(
            $dates,
            static fn (string $date): bool => (int)(new DateTimeImmutable($date))->format('N') === $isoWeekday,
        ));
    }

    /**
     * @return string[]
     */
    private function getCalendarDates(int $year): array
    {
        $dates = [];
        $end   = new DateTimeImmutable(sprintf('%d-01-01', $year + 1));
        for ($day = new DateTimeImmutable(sprintf('%d-01-01', $year)); $day < $end; $day = $day->modify('+1 day')) {
            $dates[] = $day->format(self::DATE_FORMAT);
        }

        return $dates;
    }
}
