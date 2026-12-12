<?php

declare(strict_types=1);

namespace App\KnowledgeRetrieval\Domain\Search;

/**
 * Fragmento encontrado, con lo necesario para citarlo sin volver a leerlo.
 * documentGeneration es la generación de la que salió el fragmento: mientras
 * el documento se reprocesa, la suya ya es la siguiente.
 */
final readonly class RetrievedChunk
{
    private const string SECTION_SEPARATOR = ' › ';

    /**
     * @param float|null $similarity   coseno, de -1 a 1; null si se buscó solo por palabras
     * @param bool       $staleWarning el último reproceso falló: el contenido
     *                                 puede no ser el del archivo actual
     */
    public function __construct(
        public ChunkId $chunkId,
        public SourceDocumentId $documentId,
        public SourceDepartmentId $departmentId,
        public string $documentTitle,
        public string $documentFormat,
        public int $documentGeneration,
        public string $sourceType,
        public ?string $externalId,
        public ?int $pageNumber,
        public ?string $sectionTitle,
        public string $content,
        public string $contentHash,
        public ?float $similarity,
        public bool $exactCodeMatch,
        public float $rrfScore,
        public bool $staleWarning,
    ) {
    }

    /**
     * Dónde está el fragmento dentro del documento: la hoja en XLSX, la
     * diapositiva en PPTX, la página si el formato las tiene y, si no, la
     * sección. Null si no se conoce ninguna.
     */
    public function locationLabel(): ?string
    {
        if ('xlsx' === $this->documentFormat && null !== $this->sectionTitle) {
            return 'Hoja '.explode(self::SECTION_SEPARATOR, $this->sectionTitle, 2)[0];
        }
        if (null !== $this->pageNumber) {
            return ('pptx' === $this->documentFormat ? 'Diapositiva ' : 'Página ').$this->pageNumber;
        }

        return $this->sectionTitle;
    }
}
