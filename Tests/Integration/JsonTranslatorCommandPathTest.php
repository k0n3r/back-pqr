<?php

declare(strict_types=1);

namespace App\Bundles\pqr\Tests\Integration;

use ReflectionMethod;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\LazyCommand;

/**
 * Guarda de regresión de `app:generate:json-translator-for-pqr`.
 *
 * El comando hereda de GenerateJsonTranslatorCommand del núcleo y sobrescribe getJsonFilePath().
 * Si el padre pierde el acceso al directorio del proyecto (como ocurrió al migrar a PathResolver y
 * dejar las subclases usando un `$projectDir` ya inexistente), la ruta degenera en "/public/..."
 * (raíz del filesystem) en vez de "{proyecto}/public/...". El núcleo prueba su propio comando en
 * `tests/Characterization/GeneratorCommandsTest.php`; este cubre la subclase del bundle.
 */
final class JsonTranslatorCommandPathTest extends KernelTestCase
{
    public function testTargetPathIsUnderTheProjectPublicDir(): void
    {
        self::bootKernel();
        $projectDir = self::getContainer()->getParameter('kernel.project_dir');
        $command    = (new Application(self::$kernel))->find('app:generate:json-translator-for-pqr');
        if ($command instanceof LazyCommand) {
            $command = $command->getCommand();
        }

        $path = (new ReflectionMethod($command, 'getJsonFilePath'))->invoke($command);

        self::assertSame($projectDir.'/public/views/modules/pqr/translations/en_tmp.json', $path);
    }
}
