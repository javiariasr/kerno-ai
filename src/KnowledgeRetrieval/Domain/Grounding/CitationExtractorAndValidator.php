<?php

declare(strict_types=1);

namespace App\KnowledgeRetrieval\Domain\Grounding;

use App\KnowledgeRetrieval\Domain\Conversation\Citation;
use App\KnowledgeRetrieval\Domain\Search\RelevancePolicy;
use App\KnowledgeRetrieval\Domain\Search\RetrievedChunk;

/**
 * Une las citas [1], [2]… de una respuesta con las fuentes que recibió el
 * modelo y borra del texto las que no existen. Si no queda ninguna, la
 * respuesta no tiene respaldo y se sustituye por el rechazo (D35).
 *
 * Comprueba que la fuente citada existe, no que diga lo que se le atribuye, y
 * exige una cita válida en la respuesta, no en cada frase.
 */
final class CitationExtractorAndValidator
{
    /** [1], [1, 2] o [1-3], y el enlace que pudiera llevar detrás: [1](https://…). */
    private const string MARKER = '/(?<space>[ \t]*)\[(?<numbers>\d{1,3}(?:\s*(?:,|;|-|–|y)\s*\d{1,3})*)\](?:\([^()\s]*\))?/u';

    /**
     * @param array<int, RetrievedChunk> $sources por número de cita, como en GroundedPrompt
     */
    public function validate(string $answer, array $sources): ValidatedAnswer
    {
        [$content, $cited, $discarded] = self::resolve($answer, $sources);

        $isRefusal = self::isRefusal($content);
        if ([] === $cited || $isRefusal || '' === self::withoutMarkers($content)) {
            return new ValidatedAnswer(RelevancePolicy::REFUSAL, [], $discarded, !$isRefusal);
        }

        return new ValidatedAnswer($content, self::citations($cited, $sources), $discarded);
    }

    /**
     * Respuesta cortada a mitad. Conserva el texto aunque no cite nada: las
     * citas podían venir después.
     *
     * @param array<int, RetrievedChunk> $sources
     */
    public function partial(string $answer, array $sources): ValidatedAnswer
    {
        // El corte puede dejar una cita sin cerrar: «520 euros [1».
        [$content, $cited, $discarded] = self::resolve(preg_replace('/\[[\d\s,;–-]*$/uD', '', $answer) ?? '', $sources);

        return new ValidatedAnswer($content, self::citations($cited, $sources), $discarded);
    }

    /**
     * @param array<int, RetrievedChunk> $sources
     *
     * @return array{string, list<int>, list<int>} texto, números citados y descartados
     */
    private static function resolve(string $answer, array $sources): array
    {
        $cited = [];
        $discarded = [];
        $content = preg_replace_callback(self::MARKER, static function (array $match) use ($sources, &$cited, &$discarded): string {
            $valid = [];
            foreach (self::numbers($match['numbers']) as $number) {
                if (isset($sources[$number])) {
                    $valid[$number] = $cited[$number] = true;
                } else {
                    $discarded[$number] = true;
                }
            }

            return [] === $valid ? '' : $match['space'].'['.implode('][', array_keys($valid)).']';
        }, $answer) ?? '';

        ksort($cited);
        ksort($discarded);

        return [trim($content), array_keys($cited), array_keys($discarded)];
    }

    /**
     * @param list<int>                  $numbers
     * @param array<int, RetrievedChunk> $sources
     *
     * @return list<Citation>
     */
    private static function citations(array $numbers, array $sources): array
    {
        return array_map(static fn (int $number): Citation => Citation::fromChunk($number, $sources[$number]), $numbers);
    }

    /**
     * El modelo puede añadir al rechazo un punto, comillas, negritas o una
     * cita: sigue siendo un rechazo.
     */
    private static function isRefusal(string $content): bool
    {
        $letters = static fn (string $text): string => mb_strtolower(preg_replace('/[^\p{L}]+/u', '', $text) ?? '');

        return $letters($content) === $letters(RelevancePolicy::REFUSAL);
    }

    private static function withoutMarkers(string $content): string
    {
        return preg_replace('/\[\d+\]|[^\p{L}\p{N}]+/u', '', $content) ?? '';
    }

    /**
     * @return list<int>
     */
    private static function numbers(string $list): array
    {
        $numbers = [];
        foreach (preg_split('/\s*(?:,|;|y)\s*/u', $list) ?: [] as $part) {
            $range = array_map(intval(...), preg_split('/\s*[-–]\s*/u', $part) ?: []);
            $numbers = [...$numbers, ...(2 === \count($range) && $range[0] < $range[1] ? range($range[0], $range[1]) : $range)];
        }

        return $numbers;
    }
}
