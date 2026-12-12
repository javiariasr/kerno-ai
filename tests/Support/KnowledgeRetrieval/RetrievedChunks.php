<?php

declare(strict_types=1);

namespace App\Tests\Support\KnowledgeRetrieval;

use App\KnowledgeRetrieval\Domain\Search\ChunkId;
use App\KnowledgeRetrieval\Domain\Search\RetrievedChunk;
use App\KnowledgeRetrieval\Domain\Search\SourceDepartmentId;
use App\KnowledgeRetrieval\Domain\Search\SourceDocumentId;

/**
 * Fragmentos encontrados para los tests que no pasan por la base de datos.
 */
final class RetrievedChunks
{
    public const string CHUNK = '019b3000-0000-7000-8000-00000000c001';
    public const string DOCUMENT = '019b3000-0000-7000-8000-00000000d001';
    public const string DEPARTMENT = '019b3000-0000-7000-8000-00000000a001';

    public static function chunk(
        string $content = 'La cuota mensual es de 450 euros.',
        ?float $similarity = 0.8,
        bool $exactCodeMatch = false,
        string $title = 'Tarifa 2026.pdf',
        string $format = 'pdf',
        ?int $page = 4,
        ?string $section = 'Tarifas › Mantenimiento',
        string $departmentId = self::DEPARTMENT,
        int $generation = 2,
    ): RetrievedChunk {
        return new RetrievedChunk(
            new ChunkId(self::CHUNK),
            new SourceDocumentId(self::DOCUMENT),
            new SourceDepartmentId($departmentId),
            $title,
            $format,
            $generation,
            'google_drive',
            'drive-file-1',
            $page,
            $section,
            $content,
            hash('sha256', $content),
            $similarity,
            $exactCodeMatch,
            0.03,
            false,
        );
    }
}
