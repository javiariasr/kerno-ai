<?php

declare(strict_types=1);

namespace App\Tests\Support\DocumentIngestion;

use App\DocumentIngestion\Application\Command\ProcessDocument;
use App\DocumentIngestion\Application\Processing\DocumentProcessingQueue;

/**
 * Guarda los mensajes en lugar de enviarlos: el test decide cuándo se
 * procesan (o los reenvía para simular un reintento o un mensaje obsoleto).
 */
final class RecordingDocumentProcessingQueue implements DocumentProcessingQueue
{
    /** @var list<ProcessDocument> */
    public array $messages = [];

    public function enqueue(ProcessDocument $message): void
    {
        $this->messages[] = $message;
    }

    public function last(): ProcessDocument
    {
        $last = end($this->messages);

        return false === $last ? throw new \LogicException('No hay mensajes en cola.') : $last;
    }
}
