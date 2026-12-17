<?php

declare(strict_types=1);

namespace App\Bundles\pqr\Tests\Integration;

use App\Bundles\pqr\formatos\pqr\FtPqr;
use App\Bundles\pqr\Services\FtPqrService;
use App\Service\LegacyServiceLocator;
use DateTime;
use Saia\models\documento\Documento;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Regresión: la fecha límite (y por lo tanto la tarea automática del
 * balanceador) debe vencer a las 23:59:59, no a la hora exacta de
 * radicación del documento. Antes `getDateForType()` copiaba la hora de
 * `$Created`, así que una PQR radicada de madrugada generaba una tarea
 * que expiraba minutos después de medianoche del último día hábil.
 */
final class FtPqrServiceDeadlineTest extends KernelTestCase
{
    protected function setUp(): void
    {
        self::bootKernel();
        self::getContainer()->get(LegacyServiceLocator::class);
    }

    public function testLaFechaLimiteVenceAFinDeDiaSinImportarLaHoraDeRadicacion(): void
    {
        $service = $this->buildServiceForFecha('2026-09-03 00:05:00', calendarDays: true);

        $DateTime = $service->getDateForType(true, 15);

        self::assertSame('2026-09-18', $DateTime->format('Y-m-d'));
        self::assertSame('23:59:59', $DateTime->format('H:i:s'));
    }

    /**
     * `getTaskDefaultEndDate()` ya no debe sumar 30 minutos al fin de día
     * calculado por `getDateForType()` — antes ese colchón era lo que
     * convertía 00:00:00 (hora heredada de radicación) en 00:30:00.
     */
    public function testGetTaskDefaultEndDateNoModificaLaHoraDeFinDeDia(): void
    {
        $service  = $this->buildServiceForFecha('2026-09-03 00:05:00', calendarDays: true);
        $endOfDay = new DateTime('2026-09-18 23:59:59');

        self::assertSame(
            '2026-09-18 23:59:59',
            $service->exposeGetTaskDefaultEndDate($endOfDay),
        );
    }

    /**
     * Con "días hábiles" el vencimiento salta los días no hábiles activos de `festivo`, pero no los
     * que el cliente desactivó.
     */
    public function testLaFechaLimiteEnDiasHabilesSaltaLosFestivos(): void
    {
        $this->withHolidays(['2099-03-07' => 1, '2099-03-08' => 1, '2099-03-09' => 1, '2099-03-10' => 0], function (): void {
            $service = $this->buildServiceForFecha('2099-03-05 10:30:00', calendarDays: false);

            self::assertSame('2099-03-06 23:59:59', $service->getDateForType(false, 1));
            self::assertSame('2099-03-10 23:59:59', $service->getDateForType(false, 2));
        });
    }

    public function testLosDiasDeEsperaNoCuentanLosFestivos(): void
    {
        $this->withHolidays(['2099-03-07' => 1, '2099-03-08' => 1, '2099-03-09' => 1, '2099-03-10' => 0], function (): void {
            $service = $this->buildServiceForFecha('2099-03-05 10:30:00', calendarDays: false, finishedAt: '2099-03-11 08:00:00');

            self::assertSame('3', $service->getDaysWait());
        });
    }

    /**
     * @param array<string, int> $holidays fecha => estado
     */
    private function withHolidays(array $holidays, callable $assertions): void
    {
        $connection = LegacyServiceLocator::getInstance()->getConnection();
        $connection->beginTransaction();

        try {
            foreach ($holidays as $date => $estado) {
                $connection->insert('festivo', [
                    'fecha_inicial'  => "$date 00:00:00",
                    'fecha_final'    => (new DateTime("$date +1 day"))->format('Y-m-d 00:00:00'),
                    'fk_funcionario' => 1,
                    'estado'         => $estado,
                ]);
            }
            $assertions();
        } finally {
            $connection->rollBack();
        }
    }

    private function buildServiceForFecha(string $fecha, bool $calendarDays, ?string $finishedAt = null): FtPqrService
    {
        $Documento        = new Documento();
        $Documento->fecha = $fecha;

        return new class ($Documento, $calendarDays, $finishedAt) extends FtPqrService {
            public function __construct(
                private readonly Documento $Documento,
                private readonly bool $calendarDays,
                private readonly ?string $finishedAt,
            ) {
                parent::__construct($Documento);
            }

            public function getDocument(): Documento
            {
                return $this->Documento;
            }

            public function getModel(): FtPqr
            {
                $FtPqr                      = new FtPqr();
                $FtPqr->sys_fecha_terminado = $this->finishedAt;

                return $FtPqr;
            }

            protected function isEnabledCalendarDays(): bool
            {
                return $this->calendarDays;
            }

            public function exposeGetTaskDefaultEndDate(DateTime $DateTime): string
            {
                return $this->getTaskDefaultEndDate($DateTime);
            }
        };
    }
}
