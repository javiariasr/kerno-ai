<?php

declare(strict_types=1);

namespace App\Shared\Application\Transaction;

/**
 * Transacción explícita para los casos de uso que no pasan por command.bus
 * (que ya envuelve cada comando en una transacción). Lo usa el procesamiento
 * asíncrono de documentos: las llamadas a Docling y Ollama pueden durar
 * minutos y no deben quedar dentro de una transacción abierta.
 */
interface TransactionRunner
{
    /**
     * Ejecuta la operación y confirma sus cambios, incluidas las entidades
     * pendientes del ORM. Si la operación lanza una excepción, deshace todo y
     * la relanza sin envolver. Dentro de otra transacción usa un savepoint.
     *
     * @template T
     *
     * @param callable(): T $operation
     *
     * @return T
     */
    public function run(callable $operation): mixed;
}
