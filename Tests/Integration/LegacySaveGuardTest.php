<?php

declare(strict_types=1);

namespace App\Bundles\pqr\Tests\Integration;

use App\Tests\Support\SecurityPocTestCase;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Las rutas heredadas de PQR guardan por su propio camino: con el token anónimo de generateWsToken
 * deben pasar por el mismo control del núcleo (PublicDocumentSaveGuard). La ruta con captcha ejecuta
 * este mismo método del controlador. Las rutas de adjuntos se confinan también para los funcionarios.
 */
final class LegacySaveGuardTest extends SecurityPocTestCase
{
    private const string DENIED = 'Access Denied';

    private int $format;

    protected function setUp(): void
    {
        parent::setUp();
        $this->format = $this->publishFormat('memorando');
    }

    public function testThePublicTokenCannotRewriteADocument(): void
    {
        $subject  = 'audit-'.bin2hex(random_bytes(4));
        $document = $this->fixtures->insertId('documento', ['formato_idformato' => $this->format, 'estado' => 'APROBADO']);
        $this->fixtures->insert('ft_memorando', ['documento_iddocumento' => $document, 'asunto' => $subject]);

        $response = $this->save(['documentId' => $document, 'asunto' => 'audit-rewritten']);

        self::assertStringContainsString(self::DENIED, (string) $response->getContent());
        self::assertSame($subject, $this->connection->fetchOne(
            'SELECT asunto FROM ft_memorando WHERE documento_iddocumento = ?',
            [$document],
        ));
    }

    public function testAnUnpublishedFormatIsDenied(): void
    {
        $this->publishFormat('memorando', false);

        self::assertStringContainsString(self::DENIED, (string) $this->save([])->getContent());
    }

    public function testTheCreatorCannotBeSomeoneElse(): void
    {
        $response = $this->save(['dependencia' => $this->createActiveRole()]);

        self::assertStringContainsString(self::DENIED, (string) $response->getContent());
    }

    public function testAPqrOfTheWebFilerIsAccepted(): void
    {
        $response = $this->save(['formatId' => $this->publishFormat('pqr'), 'geolocalizacion' => '0,0']);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());
        self::assertNotEmpty(json_decode((string) $response->getContent(), true)['data']['number'] ?? null);
    }

    public function testAUserCannotAttachAServerFile(): void
    {
        $role = (int) $this->connection->fetchOne(
            'SELECT MIN(iddependencia_cargo) FROM vfuncionario_dc WHERE idfuncionario = 1 AND estado_dc = 1',
        );
        if (!$role) {
            self::markTestSkipped('El funcionario de pruebas no tiene un rol activo');
        }

        $response = $this->requestAs(1, 'POST', '/api/pqr/webservice/saveDocument', [
            'formatId'         => $this->format,
            'dependencia'      => $role,
            'destino'          => $role,
            'asunto'           => 'audit',
            'contenido'        => 'audit',
            'anexos_digitales' => dirname(__DIR__, 5).'/composer.json',
        ]);

        self::assertSame(
            self::getContainer()->get(TranslatorInterface::class)->trans('archivo_no_existe_o_no_es_legible'),
            json_decode((string) $response->getContent(), true)['message'] ?? null,
            (string) $response->getContent(),
        );
    }

    /** @param array<string, mixed> $extra */
    private function save(array $extra): Response
    {
        return $this->requestWithPublicToken('POST', '/api/pqr/webservice/saveDocument', $extra + [
            'formatId'    => $this->format,
            'dependencia' => $this->publicRole(),
            'destino'     => $this->publicRole(),
            'asunto'      => 'audit',
            'contenido'   => 'audit',
        ]);
    }
}
