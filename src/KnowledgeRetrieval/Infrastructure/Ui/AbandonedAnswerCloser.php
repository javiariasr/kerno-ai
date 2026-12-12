<?php

declare(strict_types=1);

namespace App\KnowledgeRetrieval\Infrastructure\Ui;

use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;

/**
 * Cierra la respuesta en curso si PHP muere por un error fatal (límite de
 * tiempo o de memoria). Un error fatal no pasa por catch ni finally, así que
 * ChatOrchestrator no llega a cerrarla, pero sí ejecuta las funciones de
 * register_shutdown_function.
 *
 * Si el proceso muere sin ejecutar nada (kill, corte eléctrico), la respuesta
 * se queda sin latidos y la cierra la siguiente pregunta del usuario.
 */
final class AbandonedAnswerCloser
{
    private const string LOCK_TIMEOUT = '5s';

    private ?string $answerId = null;
    private bool $isRegistered = false;

    public function __construct(
        private readonly Connection $connection,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function watch(string $answerId): void
    {
        $this->answerId = $answerId;
        // Una sola vez: en modo worker, las funciones registradas se acumulan
        // de una petición a otra y solo se ejecutan al morir el worker.
        if (!$this->isRegistered) {
            $this->isRegistered = true;
            register_shutdown_function($this->closeAbandoned(...));
        }
    }

    public function release(): void
    {
        $this->answerId = null;
    }

    public function closeAbandoned(): void
    {
        if (null === $this->answerId) {
            return;
        }
        $answerId = $this->answerId;
        $this->answerId = null;

        try {
            // La conexión pudo quedar a mitad de una transacción o de una
            // consulta: se cierra y DBAL abre otra. Si PHP aún retiene la
            // antigua con la fila bloqueada, no se espera indefinidamente.
            $this->connection->close();
            $this->connection->executeStatement(\sprintf("SET lock_timeout = '%s'", self::LOCK_TIMEOUT));
            $this->connection->executeStatement(
                "UPDATE chat_messages SET status = 'failed' WHERE id = :id AND status = 'streaming'",
                ['id' => $answerId],
            );
            $this->logger->error('PHP ha terminado por un error fatal durante una respuesta del chat.', ['message_id' => $answerId]);
        } catch (\Throwable $e) {
            $this->logger->error('No se ha podido cerrar una respuesta del chat tras un error fatal.', ['message_id' => $answerId, 'exception' => $e]);
        }
    }
}
