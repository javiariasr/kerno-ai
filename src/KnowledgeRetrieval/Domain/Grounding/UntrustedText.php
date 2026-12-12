<?php

declare(strict_types=1);

namespace App\KnowledgeRetrieval\Domain\Grounding;

/**
 * Quita a un texto ajeno (documento, título o pregunta) lo que podría hacerlo
 * pasar por parte del prompt. Conserva las palabras: una orden escrita en un
 * documento sigue ahí como texto, y son las instrucciones del sistema las que
 * mandan no obedecerla.
 */
final class UntrustedText
{
    public static function neutralize(string $text): string
    {
        // Caracteres invisibles y de control, que esconden texto al lector
        // pero no al modelo, salvo tabuladores y saltos de línea.
        $text = preg_replace('/(?:(?![\n\t])[\p{Cc}\p{Cf}\p{Co}])+/u', '', $text) ?? '';

        // Marcas de turno de las plantillas de chat: escritas en un documento,
        // Ollama las convierte en los tokens de control reales del modelo.
        $text = str_replace(['<|', '|>'], ['< |', '| >'], $text);
        $text = preg_replace('/<(\/?(?:s|start_of_turn|end_of_turn|think|tool_call|tool_response))>/i', '< $1 >', $text) ?? '';
        $text = preg_replace('/\[(\/?(?:INST|SYSTEM_PROMPT|AVAILABLE_TOOLS|TOOL_RESULTS))\]/i', '($1)', $text) ?? '';

        // Delimitadores del contexto. El identificador aleatorio ya impide
        // cerrarlo; esto evita además imitaciones que confundan al modelo.
        $text = preg_replace('/<{3,}|>{3,}/', '…', $text) ?? '';
        $text = str_ireplace('DOC_CONTEXT', 'DOC-CONTEXT', $text);

        // Un [2] del propio documento se confundiría con una cita.
        return preg_replace('/\[(\d{1,3}(?:\s*[,;]\s*\d{1,3})*)\]/', '($1)', $text) ?? '';
    }

    /**
     * En una sola línea, para los títulos: un salto de línea en un nombre
     * permitiría escribir una cabecera de fuente falsa.
     */
    public static function neutralizeLine(string $text): string
    {
        return trim(preg_replace('/\s+/u', ' ', self::neutralize($text)) ?? '');
    }
}
