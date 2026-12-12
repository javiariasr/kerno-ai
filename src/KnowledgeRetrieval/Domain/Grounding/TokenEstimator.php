<?php

declare(strict_types=1);

namespace App\KnowledgeRetrieval\Domain\Grounding;

/**
 * Estimación al alza de los tokens de un texto, sin el tokenizador del
 * modelo. Cuenta las letras latinas a 3 por token y cada cifra, signo o salto
 * de línea como uno: las tablas de precios y los códigos ocupan mucho más que
 * su longitud entre tres. De cualquier otro carácter cuenta los bytes, que es
 * lo máximo que puede ocupar.
 *
 * Solo sirve para repartir el espacio. Si aun así se quedara corta, Ollama
 * rechaza el prompt en lugar de recortarlo (OllamaChatCompletionStream).
 */
final class TokenEstimator
{
    private const int LETTERS_PER_TOKEN = 3;

    public static function estimate(string $text): int
    {
        $letters = (int) preg_match_all('/\p{Latin}/u', $text);
        $singles = (int) preg_match_all('/[0-9\n]|[!-\/:-@\[-`{-~]/', $text);
        $indents = (int) preg_match_all('/[ \t]{2,}/', $text);
        $others = preg_replace('/[\p{Latin}\x00-\x7F]+/u', '', $text) ?? $text;

        return (int) ceil($letters / self::LETTERS_PER_TOKEN) + $singles + $indents + \strlen($others);
    }
}
