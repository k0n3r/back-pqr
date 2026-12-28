<?php

declare(strict_types=1);

namespace App\Bundles\pqr\Tests\Integration;

use App\Bundles\pqr\Dto\PqrDeadlineMismatch;
use App\Bundles\pqr\Entity\PqrFormField;
use App\Bundles\pqr\Entity\PqrHistory;
use App\Bundles\pqr\formatos\pqr\FtPqr;
use App\Bundles\pqr\Repository\PqrFormFieldRepository;
use App\Bundles\pqr\Repository\PqrFormRepository;
use App\Bundles\pqr\Service\PqrDeadlineReviewService;
use App\Entity\Funcionario;
use App\Service\LegacyServiceLocator;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Saia\models\tarea\Tarea;
use Saia\models\tarea\TareaEstado;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * Caso real que cubre: PQR radicadas en diciembre cuando el año siguiente no tenía días no hábiles.
 * Con 5 días hábiles desde el lunes 2098-12-29, y sin contar 2099, vencían antes de lo debido.
 */
final class RecalculateDeadlinesCommandTest extends KernelTestCase
{
    private const string RADICATED_AT = '2098-12-29';
    private const string OLD_DATE = '2099-01-03';
    private const string CORRECT_DATE = '2099-01-06';
    private const int DAYS = 5;

    private Connection $connection;
    private int $type;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->connection = self::getContainer()->get(LegacyServiceLocator::class)->getConnection();
        $this->connection->beginTransaction();

        $em   = self::getContainer()->get(EntityManagerInterface::class);
        $user = $em->getRepository(Funcionario::class)->findOneBy(['estado' => 1]);
        self::getContainer()->get(TokenStorageInterface::class)
            ->setToken(new UsernamePasswordToken($user, 'main', $user->getRoles()));

        $this->configureResponseTime();
        $this->connection->executeStatement(
            "DELETE FROM festivo WHERE fecha_inicial >= '2098-01-01' AND fecha_inicial < '2101-01-01'",
        );
        $this->insertHolidays(['2098-12-25']);
    }

    protected function tearDown(): void
    {
        $this->connection->rollBack();
        self::getContainer()->get(TokenStorageInterface::class)->setToken(null);
        parent::tearDown();
    }

    public function testSinConfirmarMuestraLaDiferenciaYNoEscribe(): void
    {
        $this->insertNextYearHolidays();
        $ftId = $this->insertPqr('T-1');

        $tester = $this->runCommand('no');

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString('T-1', $tester->getDisplay());
        self::assertStringContainsString($this->typeLabel(), $tester->getDisplay());
        self::assertStringContainsString(self::CORRECT_DATE, $tester->getDisplay());
        self::assertSame(self::OLD_DATE, $this->dueDate($ftId));
        self::assertSame([], $this->historyTypes($ftId));
    }

    public function testAlConfirmarActualizaVencimientoFechaLimiteTareaEHistorial(): void
    {
        $this->insertNextYearHolidays();
        $ftId = $this->insertPqr('T-1');
        $task = $this->insertTask('T-1', $ftId);

        $tester = $this->runCommand('yes');

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertSame(self::CORRECT_DATE, $this->dueDate($ftId));
        self::assertSame(self::CORRECT_DATE, substr((string)$this->connection->fetchOne(
            'SELECT d.fecha_limite FROM documento d INNER JOIN ft_pqr f ON f.documento_iddocumento = d.iddocumento WHERE f.idft_pqr = ?',
            [$ftId],
        ), 0, 10));
        self::assertSame(self::CORRECT_DATE.' 23:59:59', $this->connection->fetchOne(
            'SELECT fecha_final FROM tarea WHERE idtarea = ?',
            [$task],
        ));
        self::assertContains(PqrHistory::TIPO_CAMBIO_VENCIMIENTO, $this->historyTypes($ftId));

        self::assertStringContainsString('No hay fechas para actualizar', $this->runCommand('yes')->getDisplay());
    }

    /**
     * La oportunidad de una PQR cerrada depende del día en que se cerró, no del día en que se recalcula.
     */
    #[DataProvider('provideFinishedDates')]
    public function testEnUnaPqrCerradaLaOportunidadSeComparaConLaFechaDeCierre(string $finishedAt, string $expected): void
    {
        $this->insertNextYearHolidays();
        $ftId = $this->insertPqr('T-1', ft: [
            'sys_estado'          => FtPqr::ESTADO_TERMINADO,
            'sys_fecha_terminado' => "$finishedAt 09:00:00",
            'sys_oportuno'        => FtPqr::OPORTUNO_CERRADAS_FUERA_DE_TERMINO,
        ]);

        $this->runCommand('yes');

        self::assertSame(self::CORRECT_DATE, $this->dueDate($ftId));
        self::assertSame($expected, $this->connection->fetchOne('SELECT sys_oportuno FROM ft_pqr WHERE idft_pqr = ?', [$ftId]));
    }

    public static function provideFinishedDates(): iterable
    {
        yield 'cerrada dentro del plazo corregido' => ['2099-01-05', FtPqr::OPORTUNO_CERRADAS_A_TERMINO];
        yield 'cerrada después del plazo corregido' => ['2099-01-07', FtPqr::OPORTUNO_CERRADAS_FUERA_DE_TERMINO];
    }

    public function testSeDetieneSiUnAnioNoTieneDiasNoHabiles(): void
    {
        $ftId = $this->insertPqr('T-1', dueDate: '2099-01-02');

        $tester = $this->runCommand('yes');

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('2099 no tiene días no hábiles', $tester->getDisplay());
        self::assertSame('2099-01-02', $this->dueDate($ftId));
    }

    public function testLasDiferenciasConOtraCausaSoloSeActualizanSiSePide(): void
    {
        $this->insertNextYearHolidays();
        $edited  = $this->insertPqr('T-EDITED');
        $shorter = $this->insertPqr('T-SHORTER', dueDate: '2099-02-20');
        $draft   = $this->insertPqr('T-DRAFT', document: ['fecha_creacion' => '2098-12-28 10:00:00']);
        $this->connection->insert('pqr_history', [
            'idft'           => $edited,
            'fecha'          => '2098-12-30 10:00:00',
            'fk_funcionario' => 1,
            'tipo'           => PqrHistory::TIPO_CAMBIO_ESTADO,
            'idfk'           => 0,
            'descripcion'    => 'Se actualiza: fecha de vencimiento de 2099-01-05 a '.self::OLD_DATE,
        ]);

        $display = $this->runCommand('yes')->getDisplay();

        foreach (['Vencimiento cambiado desde la pantalla', 'Quedaría con menos plazo', 'Creada y radicada en días distintos'] as $reason) {
            self::assertStringContainsString($reason, $display);
        }
        self::assertSame([self::OLD_DATE, '2099-02-20', self::OLD_DATE], array_map($this->dueDate(...), [$edited, $shorter, $draft]));

        $this->runCommand('yes', ['--include-review' => true]);

        foreach ([$edited, $shorter, $draft] as $ftId) {
            self::assertSame(self::CORRECT_DATE, $this->dueDate($ftId));
        }
    }

    /**
     * Entre la tabla y la confirmación pueden cambiar los festivos o el vencimiento de la PQR.
     */
    #[DataProvider('provideStaleDates')]
    public function testNoGuardaUnaFechaDistintaDeLaRevisada(string $current, string $correct): void
    {
        $this->insertNextYearHolidays();
        $ftId     = $this->insertPqr('T-1');
        $mismatch = new PqrDeadlineMismatch($ftId, 'T-1', '', FtPqr::ESTADO_PENDIENTE, self::RADICATED_AT, $current, $correct, null);

        try {
            self::getContainer()->get(PqrDeadlineReviewService::class)->correct($mismatch);
            self::fail('Debía rechazar la corrección');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('changed after the review', $e->getMessage());
        }

        self::assertSame(self::OLD_DATE, $this->dueDate($ftId));
        self::assertSame([], $this->historyTypes($ftId));
    }

    public static function provideStaleDates(): iterable
    {
        yield 'cambió el vencimiento guardado' => ['2099-01-02', self::CORRECT_DATE];
        yield 'cambió el resultado del cálculo' => [self::OLD_DATE, '2099-01-05'];
    }

    public function testRevisarUnaPqrSinDiasConfiguradosNoDejaHistorial(): void
    {
        $this->insertNextYearHolidays();
        $this->connection->executeStatement('DELETE FROM pqr_response_times WHERE fk_sys_tipo = ?', [$this->type]);
        $ftId = $this->insertPqr('T-1');

        $this->runCommand('no');

        self::assertSame([], $this->historyTypes($ftId));
    }

    public function testRechazaFechasInvalidas(): void
    {
        self::assertSame(Command::INVALID, $this->runCommand('yes', ['from' => '2098-02-30'])->getStatusCode());
        self::assertSame(Command::INVALID, $this->runCommand('yes', ['from' => '2099-12-31'])->getStatusCode());
    }

    /**
     * @param array<string, mixed> $input
     */
    private function runCommand(string $answer, array $input = []): CommandTester
    {
        $tester = new CommandTester(new Application(self::$kernel)->find('app:pqr:recalculate-deadlines'));
        $tester->setInputs([$answer]);
        $tester->execute($input + ['from' => self::RADICATED_AT, 'to' => self::RADICATED_AT], ['interactive' => true]);

        return $tester;
    }

    /**
     * Los días se piden solo por tipo y en días hábiles, sin importar cómo esté configurada la BD de test.
     */
    private function configureResponseTime(): void
    {
        $container  = self::getContainer();
        $sysTipo    = $container->get(PqrFormFieldRepository::class)->findSysTipo();
        $form       = $container->get(PqrFormRepository::class)->findOneBy([]);
        $this->type = (int)$this->connection->fetchOne(
            'SELECT MIN(idcampo_opciones) FROM campo_opciones WHERE fk_campos_formato = ? AND estado = 1',
            [$sysTipo->getFkCamposFormato()],
        );

        $this->connection->update(
            'pqr_forms',
            ['fk_field_time' => $sysTipo->getFkCamposFormato(), 'enable_con_days' => 0],
            ['id' => $form->getId()],
        );
        $container->get(EntityManagerInterface::class)->refresh($form);

        $this->connection->executeStatement('DELETE FROM pqr_response_times WHERE fk_sys_tipo = ?', [$this->type]);
        $this->connection->insert('pqr_response_times', [
            'fk_campo_opciones' => -1,
            'fk_sys_tipo'       => $this->type,
            'number_days'       => self::DAYS,
        ]);
    }

    private function insertNextYearHolidays(): void
    {
        $this->insertHolidays(['2099-01-01', '2099-01-03', '2099-01-04']);
    }

    /**
     * @param string[] $dates
     */
    private function insertHolidays(array $dates): void
    {
        foreach ($dates as $date) {
            $this->connection->insert('festivo', [
                'fecha_inicial'  => "$date 00:00:00",
                'fecha_final'    => (new DateTimeImmutable("$date +1 day"))->format('Y-m-d 00:00:00'),
                'fk_funcionario' => 1,
                'estado'         => 1,
            ]);
        }
    }

    /**
     * @param array<string, mixed> $document
     * @param array<string, mixed> $ft
     */
    private function insertPqr(string $number, string $dueDate = self::OLD_DATE, array $document = [], array $ft = []): int
    {
        $this->connection->insert('documento', $document + [
            'numero'            => $number,
            'ejecutor'          => 1,
            'fecha'             => self::RADICATED_AT.' 10:00:00',
            'fecha_creacion'    => self::RADICATED_AT.' 09:59:00',
            'fecha_limite'      => "$dueDate 23:59:59",
            'formato_idformato' => $this->connection->fetchOne("SELECT idformato FROM formato WHERE nombre = 'pqr'"),
            'plantilla'         => 'PQR',
            'estado'            => 'APROBADO',
            'tipo_radicado'     => 1,
            'versionando'       => 0,
            'webservice'        => 0,
        ]);

        $documentId = (int)$this->connection->lastInsertId();
        $option     = $this->connection->fetchAssociative(
            'SELECT fk_campos_formato, llave, valor FROM campo_opciones WHERE idcampo_opciones = ?',
            [$this->type],
        );
        $this->connection->insert('campo_seleccionados', $option + [
            'fk_documento'      => $documentId,
            'fk_campo_opciones' => $this->type,
        ]);

        $this->connection->insert('ft_pqr', $ft + [
            'documento_iddocumento'           => $documentId,
            'dependencia'                     => 1,
            PqrFormField::FIELD_NAME_SYS_TIPO => $this->type,
            'sys_estado'                      => FtPqr::ESTADO_PENDIENTE,
            'sys_oportuno'                    => FtPqr::OPORTUNO_PENDIENTES_SIN_VENCER,
            'sys_fecha_vencimiento'           => "$dueDate 23:59:59",
        ]);

        return (int)$this->connection->lastInsertId();
    }

    private function insertTask(string $number, int $ftId): int
    {
        $this->connection->insert('tarea', [
            'nombre'        => "Resolver PQR # $number",
            'fecha_inicial' => self::OLD_DATE.' 23:59:59',
            'fecha_final'   => self::OLD_DATE.' 23:59:59',
            'estado'        => 1,
            'tipo'          => Tarea::TIPO_SIMPLE,
            'relacion'      => Tarea::RELACION_DOCUMENTO,
            'relacion_id'   => $this->connection->fetchOne('SELECT documento_iddocumento FROM ft_pqr WHERE idft_pqr = ?', [$ftId]),
            'permitir_edit' => Tarea::PERMIT_EDIT_NO,
        ]);
        $id = (int)$this->connection->lastInsertId();

        $this->connection->insert('tarea_estado', [
            'fk_tarea'       => $id,
            'fk_funcionario' => 1,
            'fecha'          => self::RADICATED_AT.' 10:00:00',
            'valor'          => TareaEstado::PENDIENTE,
            'estado'         => 1,
        ]);

        return $id;
    }

    private function typeLabel(): string
    {
        return (string)$this->connection->fetchOne('SELECT valor FROM campo_opciones WHERE idcampo_opciones = ?', [$this->type]);
    }

    private function dueDate(int $ftId): string
    {
        return substr((string)$this->connection->fetchOne(
            'SELECT sys_fecha_vencimiento FROM ft_pqr WHERE idft_pqr = ?',
            [$ftId],
        ), 0, 10);
    }

    /**
     * @return int[]
     */
    private function historyTypes(int $ftId): array
    {
        return array_map(intval(...), $this->connection->fetchFirstColumn(
            'SELECT tipo FROM pqr_history WHERE idft = ? ORDER BY id',
            [$ftId],
        ));
    }
}
