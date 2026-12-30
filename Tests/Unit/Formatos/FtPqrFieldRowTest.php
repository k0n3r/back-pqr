<?php

declare(strict_types=1);

namespace App\Bundles\pqr\Tests\Unit\Formatos;

use App\Bundles\pqr\formatos\pqr\FtPqr;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

/**
 * Regresión: mPDF no parte una fila de tabla entre páginas. Una descripción extensa dejaba la primera
 * página casi en blanco o salía con la letra ilegible, así que los textos largos van fuera de la tabla.
 */
final class FtPqrFieldRowTest extends TestCase
{
    public function testShortTextStaysInATableRow(): void
    {
        $html = $this->getFieldRow('asunto', str_repeat('a', 1000));

        self::assertStringContainsString('<tr>', $html);
        self::assertStringContainsString('<strong>ASUNTO</strong>', $html);
        self::assertStringNotContainsString('</table>', $html);
    }

    public function testLongTextLeavesTheTableAndReopensIt(): void
    {
        $text = str_repeat('ñ', 1001);
        $html = $this->getFieldRow('descripción', $text);

        self::assertStringNotContainsString('<tr>', $html);
        self::assertStringStartsWith('</table>', trim($html));
        self::assertStringEndsWith('<table class="table table-borderless" style="width:100%">', trim($html));
        self::assertStringContainsString('<strong>DESCRIPCIÓN</strong>', $html);
        self::assertStringContainsString($text, $html);
    }

    public function testTextIsEscapedInBothCases(): void
    {
        foreach (['<script>x</script>', '<script>x</script>'.str_repeat('a', 1000)] as $text) {
            $html = $this->getFieldRow('asunto', $text);

            self::assertStringNotContainsString('<script>', $html);
            self::assertStringContainsString('&lt;script&gt;x', $html);
        }
    }

    private function getFieldRow(string $label, string $value): string
    {
        $ftPqr = (new ReflectionClass(FtPqr::class))->newInstanceWithoutConstructor();

        return (new ReflectionMethod(FtPqr::class, 'getFieldRow'))->invoke($ftPqr, $label, $value);
    }
}
