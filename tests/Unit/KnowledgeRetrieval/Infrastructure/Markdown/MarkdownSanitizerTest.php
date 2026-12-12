<?php

declare(strict_types=1);

namespace App\Tests\Unit\KnowledgeRetrieval\Infrastructure\Markdown;

use App\KnowledgeRetrieval\Infrastructure\Markdown\MarkdownSanitizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MarkdownSanitizerTest extends TestCase
{
    public function testTablesAndListsAreRendered(): void
    {
        $html = self::html("| Plan | Cuota |\n|---|--:|\n| Oro | **450 €** [1] |\n\n- uno\n- dos\n\n1. `AX-200B`");

        self::assertStringContainsString('<table>', $html);
        self::assertStringContainsString('<td align="right"><strong>450 €</strong> [1]</td>', $html);
        self::assertStringContainsString("<ul>\n<li>uno</li>", $html);
        self::assertStringContainsString('<ol>', $html);
        self::assertStringContainsString('<code>AX-200B</code>', $html);
    }

    /**
     * No queda ninguna etiqueta que pueda pedir o abrir una dirección.
     */
    #[DataProvider('attacks')]
    public function testNothingCanLeaveThePage(string $markdown, string $expected): void
    {
        $html = self::html($markdown);

        self::assertSame($expected, $html);
        self::assertDoesNotMatchRegularExpression('/<(?!\/?(?:p|pre|code|em|strong|br)\b)/i', $html);
        self::assertDoesNotMatchRegularExpression('/<[^>]*\b(?:href|src|style|on\w+)\s*=/i', $html);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function attacks(): iterable
    {
        yield 'script' => ['Hola <script>alert(1)</script>', '<p>Hola &lt;script&gt;alert(1)&lt;/script&gt;</p>'];
        yield 'script en bloque' => ['<script>alert(1)</script>', '&lt;script&gt;alert(1)&lt;/script&gt;'];
        yield 'img en HTML' => ['a <img src=x onerror=alert(1)>', '<p>a &lt;img src=x onerror=alert(1)&gt;</p>'];
        yield 'imagen remota' => ['![exfil](https://malo.example/?d=secreto)', '<p>exfil</p>'];
        yield 'imagen data' => ['![x](data:image/svg+xml;base64,PHN2Zz4=)', '<p>x</p>'];
        yield 'imagen por referencia' => ["![x][r]\n\n[r]: https://malo.example/a.png", '<p>x</p>'];
        yield 'enlace externo' => ['[pincha](https://malo.example/?d=secreto)', '<p>pincha</p>'];
        yield 'enlace http' => ['[pincha](http://malo.example "título")', '<p>pincha</p>'];
        yield 'enlace javascript' => ['[pincha](javascript:alert(1))', '<p>pincha</p>'];
        yield 'enlace interno' => ['[salir](/logout)', '<p>salir</p>'];
        yield 'imagen dentro de enlace' => ['[![x](https://a.example/b)](https://a.example)', '<p>x</p>'];
        yield 'autoenlace' => ['<https://malo.example>', '<p>https://malo.example</p>'];
        yield 'dirección suelta' => ['Mira https://malo.example', '<p>Mira https://malo.example</p>'];
        yield 'cita convertida en enlace por referencia' => ["Son 450 [1].\n\n[1]: https://malo.example", '<p>Son 450 [1].</p>'];
        yield 'comillas en el texto alternativo' => ['![" onerror="alert(1)](https://a.example)', '<p>&quot; onerror=&quot;alert(1)</p>'];
    }

    public function testValidCitationsBecomeBadges(): void
    {
        $html = (new MarkdownSanitizer())->toHtml("Son **450 €** [1][3], no [2]. `x[1]`\n\n[1]: https://malo.example", [1, 3]);

        self::assertSame(2, substr_count($html, '<button'));
        self::assertStringContainsString('<button type="button" class="citation" data-action="citations#show" data-citations-number-param="1" aria-label="Ver la fuente 1">[1]</button><button', $html);
        self::assertStringContainsString('</button>, no [2]. <code>x[1]</code>', $html);
        self::assertStringNotContainsString('malo.example', $html);
    }

    public function testInfoStringOfACodeBlockCannotAddAttributes(): void
    {
        $html = self::html("```x\" onclick=\"alert(1)\ncódigo\n```");

        self::assertStringNotContainsString('onclick="', $html);
        self::assertStringContainsString('código', $html);
    }

    public function testDeepNestingAndInvalidUtf8AreHarmless(): void
    {
        self::assertStringContainsString('x', self::html(str_repeat('> ', 5000).'x'));
        self::assertStringContainsString('cuota', self::html("\xC3\x28 cuota"));
    }

    private static function html(string $markdown): string
    {
        return (new MarkdownSanitizer())->toHtml($markdown);
    }
}
