<?php

declare(strict_types=1);

namespace App\Bundles\pqr\Tests\Integration;

use App\Tests\Support\SecurityPocTestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * Las rutas heredadas de PQR guardan por su propio camino: con el token anónimo de generateWsToken
 * deben pasar por el mismo control del núcleo (PublicDocumentSaveGuard). La ruta con captcha ejecuta
 * este mismo método del controlador.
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
