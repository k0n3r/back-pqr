<?php

declare(strict_types=1);

namespace App\Bundles\pqr\Tests\Integration;

use App\Service\LegacyServiceLocator;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\KernelInterface;

/**
 * Formulario público de PQR en la zona /api/ws/pqr (docs/planes/acceso-publico-api.md, F2).
 *
 * La radicación se ejecuta dentro de una transacción del test que se revierte al final, para no
 * dejar documentos en saia_test.
 */
final class PqrPublicEndpointsTest extends KernelTestCase
{
    private const string ATTACHED_FIELD = 'sys_anexos';
    private const string EMAIL          = 'ciudadano.test@example.com';

    private KernelInterface $httpKernel;
    private Connection $connection;
    private string $tmpDir;
    private string $clientIp;

    protected function setUp(): void
    {
        $this->httpKernel = self::bootKernel();
        self::getContainer()->get(LegacyServiceLocator::class);
        $this->connection = self::getContainer()->get(Connection::class);
        $this->tmpDir     = sys_get_temp_dir().'/pqr-public-test-'.bin2hex(random_bytes(4));
        mkdir($this->tmpDir);

        // Los límites por IP guardan su estado en cache.app, que sobrevive entre ejecuciones.
        $this->clientIp = sprintf('10.%d.%d.%d', random_int(0, 255), random_int(0, 255), random_int(1, 254));
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->tmpDir.'/*') ?: []);
        @rmdir($this->tmpDir);

        parent::tearDown();
    }

    public function testNoAceptaTokenNiExigeAutenticacion(): void
    {
        $response = $this->request('GET', '/api/ws/pqr/fields/inexistente/options');

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame(['results' => []], json_decode((string) $response->getContent(), true));
    }

    public function testRechazaAnexoConExtensionNoPermitida(): void
    {
        $response = $this->upload(self::ATTACHED_FIELD, 'malicioso.php', '<?php echo 1;');

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
    }

    public function testRechazaAnexoParaUnCampoQueNoEsDeAnexos(): void
    {
        $response = $this->upload('sys_email', 'documento.pdf', '%PDF-1.4');

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
    }

    public function testRechazaRadicarConUnaReferenciaDeAnexoInventada(): void
    {
        $before   = $this->countDocuments();
        $response = $this->submit([self::ATTACHED_FIELD => str_repeat('a', 64).'.pdf']);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame($before, $this->countDocuments());
    }

    public function testRechazaRadicarConUnaRutaDelServidorComoAnexo(): void
    {
        $response = $this->submit([self::ATTACHED_FIELD => '/etc/passwd']);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
    }

    public function testRadicaIgnorandoDocumentIdYRolEnviadosPorElNavegador(): void
    {
        $upload = $this->upload(self::ATTACHED_FIELD, 'Ánexo.pdf', '%PDF-1.4 prueba');
        self::assertSame(Response::HTTP_OK, $upload->getStatusCode(), (string) $upload->getContent());
        $ref = json_decode((string) $upload->getContent(), true)['data']['ref'];

        $this->connection->beginTransaction();
        try {
            $response = $this->submit([
                self::ATTACHED_FIELD => $ref,
                'documentId'         => 1,
                'dependencia'        => 1,
                'destino_interno'    => 1,
            ]);

            self::assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());
            $number = json_decode((string) $response->getContent(), true)['data']['number'];

            $row = $this->connection->fetchAssociative(
                'SELECT d.iddocumento, d.ejecutor, d.webservice, ft.dependencia, ft.destino_interno
                   FROM documento d JOIN ft_pqr ft ON ft.documento_iddocumento = d.iddocumento
                  WHERE d.numero = ? ORDER BY d.iddocumento DESC',
                [$number],
            );

            self::assertNotFalse($row);
            self::assertNotSame(1, (int) $row['iddocumento']);
            self::assertSame(3, (int) $row['ejecutor'], 'Debe radicar como radicador_web');
            self::assertNotSame(1, (int) $row['dependencia'], 'El rol no puede venir del navegador');
            self::assertNotSame('1', (string) $row['destino_interno']);
            self::assertSame(1, (int) $row['webservice']);

            $label = $this->connection->fetchOne(
                'SELECT etiqueta FROM anexos WHERE documento_iddocumento = ?',
                [$row['iddocumento']],
            );
            self::assertSame('Ánexo.pdf', $label);
        } finally {
            $this->connection->rollBack();
        }
    }

    public function testConsultaDeEstadoExigeNumero(): void
    {
        self::assertSame(
            Response::HTTP_BAD_REQUEST,
            $this->request('GET', '/api/ws/pqr/status')->getStatusCode(),
        );
    }

    public function testSeguimientoConEnlaceInvalidoSeRechaza(): void
    {
        self::assertSame(
            Response::HTTP_BAD_REQUEST,
            $this->request('GET', '/api/ws/pqr/timeline?data=basura')->getStatusCode(),
        );
    }

    /** @param array<string, mixed> $extra */
    private function submit(array $extra): Response
    {
        $tipo = $this->connection->fetchOne(
            "SELECT co.idcampo_opciones FROM campo_opciones co
               JOIN campos_formato cf ON cf.idcampos_formato = co.fk_campos_formato
               JOIN formato f ON f.idformato = cf.formato_idformato
              WHERE f.nombre = 'pqr' AND cf.nombre = 'sys_tipo' ORDER BY co.idcampo_opciones",
        );

        return $this->request('POST', '/api/ws/pqr/documents', array_merge([
            'sys_tipo'      => $tipo,
            'sys_email'     => self::EMAIL,
            'descripcion_1' => 'Prueba automática',
        ], $extra));
    }

    private function upload(string $field, string $name, string $content): Response
    {
        $path = $this->tmpDir.'/'.bin2hex(random_bytes(4));
        file_put_contents($path, $content);

        $request = Request::create('/api/ws/pqr/files', 'POST', ['field' => $field], [], [], ['REMOTE_ADDR' => $this->clientIp]);
        $request->files->set('file', new UploadedFile($path, $name, null, null, true));

        return $this->httpKernel->handle($request);
    }

    /** @param array<string, mixed> $parameters */
    private function request(string $method, string $uri, array $parameters = []): Response
    {
        return $this->httpKernel->handle(Request::create($uri, $method, $parameters, [], [], ['REMOTE_ADDR' => $this->clientIp]));
    }

    private function countDocuments(): int
    {
        return (int) $this->connection->fetchOne('SELECT COUNT(*) FROM documento');
    }
}
