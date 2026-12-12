<?php

declare(strict_types=1);

namespace App\KnowledgeRetrieval\Domain\Completion;

enum ChatFailure: string
{
    /** Conexión rechazada o error 5xx: puede funcionar más tarde. */
    case Unreachable = 'unreachable';
    /** Demasiado tiempo sin recibir nada. */
    case TimedOut = 'timed_out';
    /** El modelo configurado no está descargado: lo resuelve un administrador. */
    case ModelNotInstalled = 'model_not_installed';
    /** Petición no válida, por ejemplo un prompt que no cabe en el contexto. */
    case Rejected = 'rejected';
    /** La respuesta se cortó o no se entiende; puede haber texto ya entregado. */
    case BrokenStream = 'broken_stream';
}
