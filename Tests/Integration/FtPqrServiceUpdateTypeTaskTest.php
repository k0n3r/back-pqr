<?php

declare(strict_types=1);

namespace App\Bundles\pqr\Tests\Integration;

use App\Bundles\pqr\Entity\PqrFormField;
use App\Bundles\pqr\formatos\pqr\FtPqr;
use App\Bundles\pqr\Repository\PqrFormFieldRepository;
use App\Entity\Funcionario;
use App\Service\LegacyServiceLocator;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Saia\models\tarea\Tarea;
use Saia\models\tarea\TareaEstado;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * Regresión: al cambiar el tipo de una PQR se actualizaba su fecha de vencimiento, pero la tarea que se
 * creó al radicar se quedaba con la fecha del tipo anterior.
 */
final class FtPqrServiceUpdateTypeTaskTest extends KernelTestCase
{
    private const string NUMBER = 'TEST-998877';
    private const string OLD_DATE = '2099-03-06 23:59:59';
    private const string NEW_DATE = '2099-03-20';

    private Connection $connection;

    /** @var int[] */
    private array $types;

    private int $documentId;
    private int $ftId;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->connection = self::getContainer()->get(LegacyServiceLocator::class)->getConnection();
        $this->connection->beginTransaction();

        $em   = self::getContainer()->get(EntityManagerInterface::class);
        $user = $em->getRepository(Funcionario::class)->findOneBy(['estado' => 1]);
        self::getContainer()->get(TokenStorageInterface::class)
            ->setToken(new UsernamePasswordToken($user, 'main', $user->getRoles()));

        $sysTipo     = self::getContainer()->get(PqrFormFieldRepository::class)->findSysTipo();
        $this->types = array_map(intval(...), $this->connection->fetchFirstColumn(
            'SELECT idcampo_opciones FROM campo_opciones WHERE fk_campos_formato = ? AND estado = 1 ORDER BY idcampo_opciones',
            [$sysTipo->getFkCamposFormato()],
        ));

        $this->insertPqr();
    }

    protected function tearDown(): void
    {
        $this->connection->rollBack();
        self::getContainer()->get(TokenStorageInterface::class)->setToken(null);
        parent::tearDown();
    }

    public function testCambiarElTipoMueveLaTareaALaNuevaFecha(): void
    {
        $task = $this->insertTask('Resolver PQR # '.self::NUMBER, TareaEstado::PENDIENTE);

        $this->updateType(self::NEW_DATE);

        self::assertSame(self::NEW_DATE, $this->expirationDate());
        self::assertSame(
            ['fecha_inicial' => self::NEW_DATE.' 23:59:59', 'fecha_final' => self::NEW_DATE.' 23:59:59'],
            $this->taskDates($task),
        );
    }

    public function testNoTocaTareasCerradasNiCreadasAMano(): void
    {
        $name     = 'Resolver PQR # '.self::NUMBER;
        $done     = $this->insertTask($name, TareaEstado::REALIZADA);
        $canceled = $this->insertTask($name, TareaEstado::CANCELADA);
        $manual   = $this->insertTask('Llamar al ciudadano', TareaEstado::PENDIENTE);

        $this->updateType(self::NEW_DATE);

        foreach ([$done, $canceled, $manual] as $task) {
            self::assertSame(self::OLD_DATE, $this->taskDates($task)['fecha_final']);
        }
    }

    public function testSinCambioDeVencimientoLaTareaQuedaIgual(): void
    {
        $task = $this->insertTask('Resolver PQR # '.self::NUMBER, TareaEstado::PENDIENTE);

        $this->updateType(substr(self::OLD_DATE, 0, 10));

        self::assertSame(self::OLD_DATE, $this->taskDates($task)['fecha_final']);
    }

    private function updateType(string $expirationDate): void
    {
        new FtPqr($this->ftId)->getService()->updateType([
            'type'           => $this->types[1],
            'subtype'        => 0,
            'dependency'     => 0,
            'expirationDate' => $expirationDate,
            'sys_frecuencia' => 0,
            'sys_impacto'    => 0,
            'sys_severidad'  => 0,
        ]);
    }

    private function insertPqr(): void
    {
        $this->connection->insert('documento', [
            'numero'            => self::NUMBER,
            'ejecutor'          => 1,
            'fecha'             => '2099-02-20 10:00:00',
            'fecha_limite'      => self::OLD_DATE,
            'formato_idformato' => $this->connection->fetchOne("SELECT idformato FROM formato WHERE nombre = 'pqr'"),
            'plantilla'         => 'PQR',
            'estado'            => 'APROBADO',
            'tipo_radicado'     => 1,
            'versionando'       => 0,
            'webservice'        => 0,
        ]);
        $this->documentId = (int)$this->connection->lastInsertId();

        $this->connection->insert('ft_pqr', [
            'documento_iddocumento' => $this->documentId,
            'dependencia' => 1,
            PqrFormField::FIELD_NAME_SYS_TIPO => $this->types[0],
            'sys_estado' => FtPqr::ESTADO_PENDIENTE,
            'sys_fecha_vencimiento' => self::OLD_DATE,
        ]);
        $this->ftId = (int)$this->connection->lastInsertId();
    }

    private function insertTask(string $name, int $state): int
    {
        $this->connection->insert('tarea', [
            'nombre'        => $name,
            'fecha_inicial' => self::OLD_DATE,
            'fecha_final'   => self::OLD_DATE,
            'estado'        => 1,
            'tipo'          => Tarea::TIPO_SIMPLE,
            'relacion'      => Tarea::RELACION_DOCUMENTO,
            'relacion_id'   => $this->documentId,
            'permitir_edit' => Tarea::PERMIT_EDIT_NO,
        ]);
        $id = (int)$this->connection->lastInsertId();

        $this->connection->insert('tarea_estado', [
            'fk_tarea'       => $id,
            'fk_funcionario' => 1,
            'fecha'          => '2099-02-20 10:00:00',
            'valor'          => $state,
            'estado'         => 1,
        ]);

        return $id;
    }

    /**
     * @return array<string, string>
     */
    private function taskDates(int $id): array
    {
        return $this->connection->fetchAssociative(
            'SELECT fecha_inicial, fecha_final FROM tarea WHERE idtarea = ?',
            [$id],
        );
    }

    private function expirationDate(): string
    {
        return substr((string)$this->connection->fetchOne(
            'SELECT sys_fecha_vencimiento FROM ft_pqr WHERE idft_pqr = ?',
            [$this->ftId],
        ), 0, 10);
    }
}
