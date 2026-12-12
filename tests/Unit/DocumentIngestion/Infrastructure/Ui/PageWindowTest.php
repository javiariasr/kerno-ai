<?php

declare(strict_types=1);

namespace App\Tests\Unit\DocumentIngestion\Infrastructure\Ui;

use App\DocumentIngestion\Infrastructure\Ui\PageWindow;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PageWindowTest extends TestCase
{
    /**
     * @param list<int|null> $expected null es la elipsis
     */
    #[DataProvider('windows')]
    public function testShowsTheEndsAndTheNeighbours(int $page, int $pageCount, array $expected): void
    {
        self::assertSame($expected, PageWindow::around($page, $pageCount));
    }

    /**
     * @return iterable<string, array{int, int, list<int|null>}>
     */
    public static function windows(): iterable
    {
        yield 'en medio' => [8, 16, [1, null, 6, 7, 8, 9, 10, null, 16]];
        yield 'primera' => [1, 16, [1, 2, 3, null, 16]];
        yield 'última' => [16, 16, [1, null, 14, 15, 16]];
        yield 'una elipsis no sustituye a una sola página' => [5, 9, [1, 2, 3, 4, 5, 6, 7, 8, 9]];
        yield 'cabe entera' => [2, 4, [1, 2, 3, 4]];
        yield 'una página' => [1, 1, [1]];
    }
}
