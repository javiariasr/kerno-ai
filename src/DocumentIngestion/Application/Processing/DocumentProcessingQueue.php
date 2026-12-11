<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Application\Processing;

use App\DocumentIngestion\Application\Command\ProcessDocument;

/**
 * Pone en cola el procesamiento de un documento para el worker.
 */
interface DocumentProcessingQueue
{
    public function enqueue(ProcessDocument $message): void;
}
