<?php

declare(strict_types=1);

namespace App\Bundles\pqr\Tests\Integration;

use App\Bundles\pqr\Entity\PqrForm;
use App\Bundles\pqr\formatos\pqr\FtPqr;
use App\Bundles\pqr\Services\FtPqrService;
use App\Service\LegacyServiceLocator;
use App\Tests\Support\DbFixtureFactory;
use Doctrine\DBAL\Connection;
use Saia\models\documento\Documento;
use Saia\models\Tercero;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Regresión: los que radican sin identificación comparten la misma (`IDENTIFICACION_INDEFINIDA`), y la PQR
 * buscaba por ella. Tomaba el tercero de otra persona, lo inactivaba, y hacía esperar por esa misma fila a todas
 * las PQR simultáneas sin identificación.
 */
final class FtPqrServiceTerceroTest extends KernelTestCase
{
    private Connection $connection;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->connection = self::getContainer()->get(LegacyServiceLocator::class)->getConnection();
        $this->connection->beginTransaction();
        // findByAttributes() trae el primero: que sea el que crea el test y no uno que ya esté en la BD.
        $this->connection->update('tercero', ['estado' => 0], ['identificacion' => Tercero::IDENTIFICACION_INDEFINIDA]);
    }

    protected function tearDown(): void
    {
        $this->connection->rollBack();
        parent::tearDown();
    }

    public function testSinIdentificacionNoInactivaElTerceroDeOtraPersona(): void
    {
        $other = $this->insertTercero(Tercero::IDENTIFICACION_INDEFINIDA, 'ajena@example.test');

        $tercero = $this->createTercero('propia@example.test');

        self::assertNotSame($other, (int)$tercero->getPK());
        self::assertSame('propia@example.test', $tercero->correo);
        self::assertSame(1, $this->estado($other), 'La otra persona sigue activa');
    }

    public function testSinIdentificacionReemplazaElTerceroDelMismoCorreo(): void
    {
        $previous = $this->insertTercero(Tercero::IDENTIFICACION_INDEFINIDA, 'propia@example.test');

        $tercero = $this->createTercero('propia@example.test');

        self::assertSame(0, $this->estado($previous));
        self::assertSame(1, $this->estado((int)$tercero->getPK()));
    }

    private function createTercero(string $email): Tercero
    {
        $ftPqr = new FtPqr(new DbFixtureFactory($this->connection)->insertId('ft_pqr', ['sys_email' => $email]));

        $service = new class ($ftPqr) extends FtPqrService {
            public function __construct(private readonly FtPqr $ftPqr)
            {
                parent::__construct(new Documento());
            }

            public function getModel(): FtPqr
            {
                return $this->ftPqr;
            }

            public function getPqrForm(): PqrForm
            {
                // El formulario no pide identificación: solo indica de dónde sale el nombre.
                return new PqrForm()->setResponseConfiguration(['tercero' => [['name' => 'nombre', 'value' => []]]]);
            }
        };
        $service->createTercero();

        return new Tercero($ftPqr->sys_tercero);
    }

    private function insertTercero(string $identification, string $email): int
    {
        $this->connection->insert('tercero', [
            'nombre'              => 'Persona Ajena',
            'identificacion'      => $identification,
            'tipo_identificacion' => Tercero::TIPO_IDENTIFICACION_CC,
            'tipo'                => Tercero::TIPO_NATURAL,
            'correo'              => $email,
            'estado'              => 1,
            'indicativo'          => 57,
        ]);

        return (int)$this->connection->lastInsertId();
    }

    private function estado(int $id): int
    {
        return (int)$this->connection->fetchOne('SELECT estado FROM tercero WHERE idtercero = ?', [$id]);
    }
}
