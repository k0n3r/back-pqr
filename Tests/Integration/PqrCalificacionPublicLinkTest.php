<?php

declare(strict_types=1);

namespace App\Bundles\pqr\Tests\Integration;

use App\Service\LegacyServiceLocator;
use App\Tests\Support\DbFixtureFactory;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Saia\controllers\CryptController;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\KernelInterface;

/**
 * Calificar una respuesta PQR por enlace en /api/ws/forms (docs/planes/acceso-publico-api.md del
 * núcleo, F4): el `?d=` de documento_expuesto (tipo hijo) se canjea por una capacidad ligada a la
 * respuesta, y con ella se crea UNA calificación vinculada a esa respuesta. El mecanismo es del
 * núcleo, que prueba el resto en `tests/Integration/Security/PublicDocumentLinkEndpointsTest.php`;
 * aquí va el caso del formato hijo `pqr_calificacion`, que solo existe con este bundle.
 * Todo corre en una transacción que se revierte: la respuesta PQR padre la crea el propio test, así
 * que no hace falta limpiar lo que inserta la fábrica.
 */
final class PqrCalificacionPublicLinkTest extends KernelTestCase
{
    private const string CALIFICACION = '/api/ws/forms/pqr_calificacion';
    private const int TYPE_CHILD      = 2;

    private KernelInterface $httpKernel;
    private Connection $connection;
    private string $clientIp;
    private DbFixtureFactory $fx;

    protected function setUp(): void
    {
        $this->httpKernel = self::bootKernel();
        self::getContainer()->get(LegacyServiceLocator::class);
        $this->connection = self::getContainer()->get(Connection::class);
        $this->connection->beginTransaction();
        $this->fx = new DbFixtureFactory($this->connection);

        // Los límites por IP guardan su estado en cache.app, que sobrevive entre ejecuciones.
        $this->clientIp = sprintf('10.%d.%d.%d', random_int(0, 255), random_int(0, 255), random_int(1, 254));
    }

    protected function tearDown(): void
    {
        $this->connection->rollBack();
        parent::tearDown();
    }

    public function testChildFormRequiresTheParentLinkAndIsBoundToTheParent(): void
    {
        $parent = $this->createAnswer();

        $calificacionFormat = $this->formatId('pqr_calificacion');
        $answers = [
            'experiencia_gestion'  => $this->firstOption($calificacionFormat, 'experiencia_gestion'),
            'experiencia_servicio' => $this->firstOption($calificacionFormat, 'experiencia_servicio'),
            'ft_pqr_respuesta'     => 999999,
            'anterior'             => 1,
        ];

        self::assertSame(Response::HTTP_BAD_REQUEST, $this->request('POST', self::CALIFICACION.'/documents', $answers)->getStatusCode());

        $parentId   = (int) $parent['iddocumento'];
        $capability = $this->exchange(self::CALIFICACION, $this->expose($parentId, $calificacionFormat, self::TYPE_CHILD));
        $maxFtId    = (int) $this->connection->fetchOne('SELECT COALESCE(MAX(idft_pqr_calificacion), 0) FROM ft_pqr_calificacion');

        $response = $this->request('POST', self::CALIFICACION.'/documents', $answers, $capability);
        self::assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());

        $child = $this->connection->fetchAssociative(
            'SELECT documento_iddocumento, ft_pqr_respuesta FROM ft_pqr_calificacion WHERE idft_pqr_calificacion > ?',
            [$maxFtId],
        );
        self::assertSame((int) $parent['idft_pqr_respuesta'], (int) $child['ft_pqr_respuesta'], 'El padre sale de la capacidad, no del cuerpo');
        self::assertSame(1, (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM documento_vinculado WHERE origen = ? AND destino = ?',
            [$parentId, (int) $child['documento_iddocumento']],
        ));

        self::assertSame(
            Response::HTTP_UNAUTHORIZED,
            $this->request('POST', self::CALIFICACION.'/documents', $answers, $capability)->getStatusCode(),
            'La capacidad del hijo es de un solo uso',
        );
    }

    /**
     * Respuesta PQR mínima, padre de la calificación, colgada de su PQR (la radicación del hijo sube
     * hasta el documento raíz por `ft_pqr_respuesta.ft_pqr`).
     *
     * @return array{iddocumento: int, idft_pqr_respuesta: int}
     */
    private function createAnswer(): array
    {
        $pqrId      = $this->fx->insertId('ft_pqr', ['documento_iddocumento' => $this->createDocument('pqr')]);
        $documentId = $this->createDocument('pqr_respuesta');

        return [
            'iddocumento'        => $documentId,
            'idft_pqr_respuesta' => $this->fx->insertId('ft_pqr_respuesta', [
                'documento_iddocumento' => $documentId,
                'ft_pqr'                => $pqrId,
                'asunto'                => 'Respuesta PQR de prueba',
            ]),
        ];
    }

    private function createDocument(string $format): int
    {
        $now = date('Y-m-d H:i:s');

        return $this->fx->insertId('documento', [
            'numero'            => 1,
            'fecha'             => $now,
            'fecha_creacion'    => $now,
            'formato_idformato' => $this->formatId($format),
            'plantilla'         => $format,
            'estado'            => 'APROBADO',
            'descripcion'       => "Documento $format de prueba",
        ]);
    }

    /**
     * El id de un formato cambia entre bases, así que se busca por nombre.
     */
    private function formatId(string $name): int
    {
        $id = $this->connection->fetchOne('SELECT idformato FROM formato WHERE nombre = ?', [$name]);
        self::assertNotFalse($id, "No existe el formato $name en la BD de test");

        return (int) $id;
    }

    private function expose(int $documentId, int $formatId, int $type, string $expires = '+1 hour'): string
    {
        $this->connection->insert('documento_expuesto', [
            'fk_documento' => $documentId,
            'fk_formato'   => $formatId,
            'tipo'         => $type,
            'fecha'        => (new DateTimeImmutable($expires))->format('Y-m-d H:i:s'),
        ]);

        return CryptController::encrypt((string) json_encode((int) $this->connection->lastInsertId()));
    }

    private function exchange(string $form, string $link): string
    {
        $response = $this->request('POST', $form.'/access', ['d' => $link]);
        self::assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());

        return json_decode((string) $response->getContent(), true)['data']['capability'];
    }

    private function firstOption(int $formatId, string $fieldName): int
    {
        return (int) $this->connection->fetchOne(
            'SELECT MIN(co.idcampo_opciones) FROM campo_opciones co
               JOIN campos_formato cf ON cf.idcampos_formato = co.fk_campos_formato
              WHERE cf.formato_idformato = ? AND cf.nombre = ?',
            [$formatId, $fieldName],
        );
    }

    /** @param array<string, mixed> $parameters */
    private function request(string $method, string $uri, array $parameters = [], ?string $capability = null): Response
    {
        $server = ['REMOTE_ADDR' => $this->clientIp];
        if ($capability !== null) {
            $server['HTTP_X_CAPABILITY'] = $capability;
        }

        return $this->httpKernel->handle(Request::create($uri, $method, $parameters, [], [], $server));
    }
}
