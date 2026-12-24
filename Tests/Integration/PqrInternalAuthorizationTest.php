<?php

declare(strict_types=1);

namespace App\Bundles\pqr\Tests\Integration;

use App\Tests\Support\SecurityPocTestCase;
use PHPUnit\Framework\Attributes\Group;
use Saia\controllers\CryptController;

/**
 * Prueba de concepto de la auditoría (h8: pqr-ftpqr-idft-idor, pqr-decrypt-generic-oracle y
 * pqr-config-endpoints-no-authz): las rutas internas de PQR solo exigen sesión. Afirma el
 * comportamiento seguro con un funcionario de perfil general, así que falla hoy (security-open).
 */
#[Group('security-open')]
final class PqrInternalAuthorizationTest extends SecurityPocTestCase
{
    public function testAUserCannotReadTheCitizenOfAnUnrelatedPqr(): void
    {
        $citizen = random_int(100_000_000, 999_999_999);
        $format  = $this->connection->fetchOne("SELECT idformato FROM formato WHERE nombre_tabla = 'ft_pqr'");
        if ($format === false) {
            self::markTestSkipped('La BD de pruebas no tiene el formato PQR');
        }
        $ftId    = $this->fixtures->insertId('ft_pqr', [
            'sys_tercero'           => $citizen,
            'documento_iddocumento' => $this->fixtures->insertId('documento', ['formato_idformato' => $format, 'plantilla' => 'pqr']),
        ]);

        $response = $this->requestAs($this->createUser(), 'GET', "/api/pqr/$ftId/externalUser");

        self::assertStringNotContainsString((string) $citizen, (string) $response->getContent());
    }

    public function testDecryptDoesNotOpenValuesOfOtherFeatures(): void
    {
        $secret = 'audit-'.bin2hex(random_bytes(6));

        $response = $this->requestAs(
            $this->createUser(),
            'GET',
            '/api/pqr/decrypt?dataCrypt='.rawurlencode(CryptController::encrypt(json_encode(['secret' => $secret], JSON_THROW_ON_ERROR))),
        );

        self::assertStringNotContainsString($secret, (string) $response->getContent());
    }

    public function testAUserCannotDeactivateAFieldOfThePublicForm(): void
    {
        $fieldId = $this->fixtures->insertId('pqr_form_fields', ['name' => 'audit_'.uniqid(), 'label' => 'Audit', 'active' => 1, 'is_system' => 0]);

        $response = $this->requestAs($this->createUser(), 'PUT', "/api/pqr/formField/$fieldId/inactive");

        self::assertSame(
            1,
            (int) $this->connection->fetchOne('SELECT active FROM pqr_form_fields WHERE id = ?', [$fieldId]),
            (string) $response->getContent(),
        );
    }
}
