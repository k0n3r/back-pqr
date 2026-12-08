<?php

declare(strict_types=1);

namespace App\Bundles\pqr\Tests\Integration;

use App\Bundles\pqr\Controller\WebserviceController;
use App\EventSubscriber\middlewares\RequiresCaptchaForPublicToken;
use App\Service\LegacyServiceLocator;
use App\Service\Security\PublicTokenCaptchaGuard;
use App\Service\Security\RecaptchaVerifier;
use App\Service\TokenGenerator;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use ReflectionMethod;
use Saia\controllers\JwtController;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * A15 de la auditoría: la ruta heredada "sin captcha" de PQR (`/api/pqr/webservice/*`) dejaba
 * radicar con el token anónimo de generateWsToken aunque el captcha estuviera configurado: bastaba
 * llamarla directo. El guard es del núcleo, que prueba su propia ruta (`/api/webservice/*`) en
 * `tests/Integration/Security/LegacyNoCaptchaRouteTest.php`; este test cubre la de PQR.
 * Con captcha configurado, PublicTokenCaptchaGuard lo exige en modo `enforce`
 * (APP_PUBLIC_LEGACY_TOKEN_MODE en .env.test); el modo `log` lo cubre PublicTokenCaptchaGuardTest
 * del núcleo.
 *
 * El captcha se "configura" reemplazando RecaptchaVerifier en el contenedor (claves de prueba y un
 * Google simulado que falla si se consulta), antes de que se construya KernelSubscriber.
 * El canal db (DbHandler) escribe con el EntityManager por defecto —no existe un EntityManager
 * `logger`—, así que en test va a la BD de test, no a la de la conexión `logger` que usa
 * DbGlobalHandler. Igual se borra lo que deja, porque esa BD persiste entre corridas.
 */
final class LegacyNoCaptchaRouteTest extends KernelTestCase
{
    private const string PQR_LEGACY_PATH = '/api/pqr/webservice/saveDocument';

    private ?string $ip = null;

    protected function tearDown(): void
    {
        if ($this->ip !== null) {
            // Lo del guard y lo del verificador (token ausente) para la IP de este test.
            $this->connection()->executeStatement(
                "DELETE FROM core_logger WHERE message IN (:messages) AND JSON_UNQUOTE(JSON_EXTRACT(extra, '$.ip')) = :ip",
                [
                    'messages' => [PublicTokenCaptchaGuard::LOG_MESSAGE, RecaptchaVerifier::LOG_MESSAGE],
                    'ip'       => $this->ip,
                ],
                ['messages' => ArrayParameterType::STRING],
            );
        }

        parent::tearDown();
    }

    /**
     * Si alguien quita el atributo, la ruta vuelve a ser un atajo para saltarse el captcha.
     */
    public function testLegacyNoCaptchaActionCarriesTheAttribute(): void
    {
        self::assertNotSame(
            [],
            (new ReflectionMethod(WebserviceController::class, 'saveDocument'))->getAttributes(RequiresCaptchaForPublicToken::class),
            WebserviceController::class.'::saveDocument debe llevar #[RequiresCaptchaForPublicToken]',
        );
    }

    public function testPublicTokenWithoutCaptchaIsRejectedAndLogged(): void
    {
        $kernel   = $this->bootWithCaptchaConfigured();
        $this->ip = $this->randomTestIp();

        $response = $this->post($kernel, $this->publicToken($kernel));

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame(1, $this->guardLogRows(), 'El intento debe quedar en core_logger (canal db)');
    }

    public function testIntegrationTokenIsNotAskedForCaptcha(): void
    {
        $kernel   = $this->bootWithCaptchaConfigured();
        $this->ip = $this->randomTestIp();

        // Token de integrador real: IntegrationTokenChecker exige que su client_id sea una
        // credencial activa de validacion_conexion.
        $connection = self::getContainer()->get(Connection::class);
        $connection->insert('validacion_conexion', [
            'nombre'       => 'captcha_test_'.bin2hex(random_bytes(6)),
            'password'     => password_hash('no-se-usa-en-este-test', PASSWORD_DEFAULT),
            'descripcion'  => 'LegacyNoCaptchaRouteTest',
            'estado'       => 1,
            'tiempo_token' => 3600,
        ]);
        $credentialId = (int) $connection->lastInsertId();

        try {
            $token = JwtController::create(
                ['id' => 3, 'web_service' => true, 'scope' => TokenGenerator::SCOPE, 'client_id' => $credentialId],
                3600,
            );

            // Sin formatId el controlador responde su propio error de validación: lo que importa es
            // que pasó el firewall, llegó al controlador (no lo frenó el captcha) y que no quedó
            // registro del guard.
            $response = $this->post($kernel, $token);

            self::assertNotSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode(), (string) $response->getContent());
            self::assertStringNotContainsString('Invalid Captcha', (string) $response->getContent());
            self::assertSame(0, $this->guardLogRows());
        } finally {
            $connection->delete('validacion_conexion', ['idvalidacion_conexion' => $credentialId]);
        }
    }

    private function bootWithCaptchaConfigured(): KernelInterface
    {
        $kernel    = self::bootKernel();
        $container = self::getContainer();

        $container->set(RecaptchaVerifier::class, new RecaptchaVerifier(
            'secreta-de-prueba',
            'publica-de-prueba',
            $container->get('monolog.logger.db'),
            new MockHttpClient(static function (): ResponseInterface {
                self::fail('Sin token de captcha no debe consultarse a Google');
            }),
            $container->get('request_stack'),
            0.5,
            'log',
        ));

        $container->get(LegacyServiceLocator::class);

        return $kernel;
    }

    private function post(KernelInterface $kernel, ?string $token): Response
    {
        $request = Request::create(self::PQR_LEGACY_PATH, 'POST');
        $request->server->set('REMOTE_ADDR', $this->ip);
        $request->headers->set('Authorization', 'Bearer '.$token);

        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);

        return $response;
    }

    private function publicToken(KernelInterface $kernel): string
    {
        $request = Request::create('/api/public/generateWsToken', 'GET');
        $request->server->set('REMOTE_ADDR', $this->ip);
        $data = json_decode((string) $kernel->handle($request)->getContent(), true);

        self::assertIsString($data['data']['token'] ?? null, 'generateWsToken debe devolver un token');

        return $data['data']['token'];
    }

    private function guardLogRows(): int
    {
        return (int) $this->connection()->executeQuery(
            "SELECT COUNT(*) FROM core_logger WHERE message = :message AND JSON_UNQUOTE(JSON_EXTRACT(extra, '$.ip')) = :ip",
            ['message' => PublicTokenCaptchaGuard::LOG_MESSAGE, 'ip' => $this->ip],
        )->fetchOne();
    }

    private function connection(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }

    private function randomTestIp(): string
    {
        return sprintf('10.%d.%d.%d', random_int(1, 254), random_int(1, 254), random_int(1, 254));
    }
}
