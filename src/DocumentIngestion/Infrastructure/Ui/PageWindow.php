<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Infrastructure\Ui;

/**
 * Números de página que se muestran: la primera, la última y las cercanas a
 * la actual.
 */
final class PageWindow
{
    private const int NEIGHBOURS = 2;

    /**
     * @return list<int|null> null es una elipsis
     */
    public static function around(int $page, int $pageCount): array
    {
        $window = [];
        $previous = 0;
        foreach (range(1, $pageCount) as $number) {
            if (1 !== $number && $pageCount !== $number && abs($number - $page) > self::NEIGHBOURS) {
                continue;
            }
            $skipped = $number - $previous - 1;
            if ($skipped > 0) {
                // Una elipsis en lugar de una sola página ocuparía lo mismo.
                $window[] = 1 === $skipped ? $number - 1 : null;
            }
            $window[] = $previous = $number;
        }

        return $window;
    }
}
