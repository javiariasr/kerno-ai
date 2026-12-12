<?php

declare(strict_types=1);

namespace App\Tests\Unit\KnowledgeRetrieval\Domain\Search;

use App\KnowledgeRetrieval\Domain\Search\ExactCodes;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ExactCodesTest extends TestCase
{
    /**
     * @param list<string> $expected
     */
    #[DataProvider('questions')]
    public function testExtractsCodes(string $question, array $expected): void
    {
        self::assertSame($expected, ExactCodes::in($question));
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function questions(): iterable
    {
        yield 'CIF' => ['¿Qué contrato tiene el CIF B12345678?', ['B12345678']];
        yield 'DNI' => ['Datos de 12345678Z', ['12345678Z']];
        yield 'referencia con año y barra' => ['Importe del presupuesto PRE-2026/0145.', ['PRE-2026/0145']];
        yield 'SKU entre paréntesis' => ['Precio del filtro (AX-200B), por favor', ['AX-200B']];
        yield 'número largo' => ['Estado del expediente 2026001', ['2026001']];
        yield 'número con barra' => ['Factura 2026/0145', ['2026/0145']];
        yield 'varios, en orden' => ['Compara AX-200B con AX-300C', ['AX-200B', 'AX-300C']];
        yield 'repetido con otras mayúsculas' => ['ax-200b o AX-200B', ['ax-200b']];
        yield 'letras con acento' => ['Expediente Ñ-1234/A', ['Ñ-1234/A']];

        yield 'sin números' => ['¿Cuál es la política de vacaciones?', []];
        yield 'año' => ['¿Quién ganó el mundial de 2010?', []];
        yield 'periodos' => ['Ventas 2025-2026 y 2025/26', []];
        yield 'fechas' => ['Reunión del 12/05/2026 o 2026-05-12 o 1.2.2026', []];
        yield 'importes' => ['Pagamos 1.250.000,50 y 1250,50 y 3.5', []];
        yield 'cantidades' => ['Un archivo de 100MB y 50kg', []];
        yield 'demasiado corto' => ['El A4 o el H2O', []];
    }
}
