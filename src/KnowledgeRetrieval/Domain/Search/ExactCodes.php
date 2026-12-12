<?php

declare(strict_types=1);

namespace App\KnowledgeRetrieval\Domain\Search;

/**
 * Códigos de una pregunta (CIF, referencias, SKU, números de expediente) que
 * deben buscarse tal cual. Un fragmento que contiene uno se da por relevante
 * aunque su similitud semántica sea baja, así que aquí se prefiere dejar
 * fuera un caso dudoso: un año o un importe aparecen en cualquier documento,
 * y la búsqueda léxica los tiene en cuenta igualmente.
 */
final class ExactCodes
{
    private const int MIN_ALPHANUMERICS = 4;
    private const int MIN_DIGITS_WITHOUT_LETTERS = 5;

    /** Letras y números, con separadores solo entre ellos: PRE-2026/0145. */
    private const string TOKEN = '/(?<![\p{L}\p{N}])[\p{L}\p{N}]+(?:[-\/._][\p{L}\p{N}]+)*(?:,\d+)?(?![\p{L}\p{N}])/u';

    private const array NOT_CODES = [
        '/^\d{1,4}[-\/.]\d{1,2}[-\/.]\d{1,4}$/D',     // fechas: 12/05/2026, 2026-05-12
        '/^(?:19|20)\d{2}[-\/](?:19|20)?\d{2}$/D',    // periodos: 2025-2026, 2025/26
        '/^\d{1,3}(?:\.\d{3})+(?:,\d+)?$/D',          // importes: 1.250.000,50
        '/^\d+[.,]\d{1,2}$/D',                        // decimales: 1250,50
        '/^\d{1,4}\p{L}{1,3}$/Du',                    // cantidades: 100MB, 50kg
    ];

    /**
     * @return list<string> en el orden de la pregunta, sin repetir (sin
     *                      distinguir mayúsculas)
     */
    public static function in(string $text): array
    {
        preg_match_all(self::TOKEN, $text, $matches);

        $codes = [];
        foreach ($matches[0] as $token) {
            if (self::isCode($token)) {
                $codes[mb_strtoupper($token)] ??= $token;
            }
        }

        return array_values($codes);
    }

    private static function isCode(string $token): bool
    {
        $digits = (int) preg_match_all('/\d/', $token);
        $letters = (int) preg_match_all('/\p{L}/u', $token);
        if (0 === $digits) {
            return false;
        }
        if (0 === $letters ? $digits < self::MIN_DIGITS_WITHOUT_LETTERS : $digits + $letters < self::MIN_ALPHANUMERICS) {
            return false;
        }

        foreach (self::NOT_CODES as $pattern) {
            if (1 === preg_match($pattern, $token)) {
                return false;
            }
        }

        return true;
    }
}
