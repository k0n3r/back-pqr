<?php

declare(strict_types=1);

namespace App\Bundles\pqr\Tests\Unit\Service;

use App\Bundles\pqr\Service\PqrFormService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

/**
 * Columnas de los reportes de PQR. La grilla pinta cada valor como HTML: los tipos que se guardan tal
 * como los escribe el ciudadano deben llevar `escape`.
 */
final class PqrFormServiceReportColumnTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string, bool}>
     */
    public static function types(): iterable
    {
        yield 'Text ya se guarda con entidades' => ['Text', '{*campo*}', false];
        yield 'Textarea se escapa'              => ['Textarea', '{*campo*}', true];
        yield 'Email se escapa'                 => ['Email', '{*campo*}', true];
        yield 'los demás usan su función'       => ['Radio', '{*get_campo@idft,campo*}', false];
    }

    #[DataProvider('types')]
    public function testColumnByFieldType(string $type, string $expectedField, bool $escaped): void
    {
        $service = (new ReflectionClass(PqrFormService::class))->newInstanceWithoutConstructor();
        $column  = (new ReflectionMethod(PqrFormService::class, 'getReportColumn'))->invoke($service, [
            'label'     => 'Campo',
            'name'      => 'campo',
            'type_saia' => $type,
        ]);

        self::assertSame('CAMPO', $column['title']);
        self::assertSame($expectedField, $column['field']);
        self::assertSame($escaped, $column['escape'] ?? false);
    }
}
