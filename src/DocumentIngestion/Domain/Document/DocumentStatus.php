<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Domain\Document;

/**
 * Ciclo de vida de un documento:
 *
 *   pending -> extracting -> embedding -> indexed
 *   pending | extracting | embedding -> failed
 *   failed | indexed -> pending          (reintento o reprocesado)
 *   cualquiera salvo deleted -> deleted  (borrado lógico, final)
 *
 * extracting -> extracting, embedding -> embedding y embedding -> extracting
 * existen porque Messenger vuelve a entregar el mensaje si el worker muere a
 * mitad de proceso: el handler retoma desde el estado en que se quedó, y
 * vuelve a extraer si ya no tiene el resultado de la extracción.
 */
enum DocumentStatus: string
{
    case Pending = 'pending';
    case Extracting = 'extracting';
    case Embedding = 'embedding';
    case Indexed = 'indexed';
    case Failed = 'failed';
    case Deleted = 'deleted';

    public function canTransitionTo(self $target): bool
    {
        return \in_array($target, $this->allowedTargets(), true);
    }

    /**
     * El documento está en cola o procesándose: la interfaz sigue
     * consultando su estado.
     */
    public function isInProgress(): bool
    {
        return match ($this) {
            self::Pending, self::Extracting, self::Embedding => true,
            self::Indexed, self::Failed, self::Deleted => false,
        };
    }

    /**
     * @return list<self>
     */
    private function allowedTargets(): array
    {
        return match ($this) {
            self::Pending => [self::Extracting, self::Failed, self::Deleted],
            self::Extracting => [self::Extracting, self::Embedding, self::Failed, self::Deleted],
            self::Embedding => [self::Embedding, self::Extracting, self::Indexed, self::Failed, self::Deleted],
            self::Indexed, self::Failed => [self::Pending, self::Deleted],
            self::Deleted => [],
        };
    }
}
