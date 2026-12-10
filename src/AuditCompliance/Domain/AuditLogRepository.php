<?php

declare(strict_types=1);

namespace App\AuditCompliance\Domain;

/**
 * Solo se puede añadir: no hay métodos para modificar ni borrar registros.
 */
interface AuditLogRepository
{
    /**
     * Si hay una transacción abierta (la del command.bus), el registro forma
     * parte de ella y se deshace con ella; si no, se escribe al momento.
     */
    public function append(AuditLog $entry): void;
}
