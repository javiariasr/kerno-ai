<?php

declare(strict_types=1);

/*
 * Proceso aparte para AbandonedAnswerCloserTest: genera una respuesta y
 * muere, o no, por el límite de tiempo de PHP. Escribe lo que se ejecuta.
 */

use App\KnowledgeRetrieval\Infrastructure\Ui\AbandonedAnswerCloser;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Psr\Log\NullLogger;

require dirname(__DIR__, 3).'/vendor/autoload.php';

final class PrintingConnection extends Connection
{
    public function close(): void
    {
        echo "close\n";
    }

    public function executeStatement(string $sql, array $params = [], array $types = []): int
    {
        echo strtok($sql, ' '), ' ', json_encode($params), "\n";

        return 1;
    }
}

// DBAL no conecta hasta la primera consulta, y aquí no llega ninguna.
$connection = DriverManager::getConnection(['driver' => 'pdo_pgsql', 'wrapperClass' => PrintingConnection::class]);
$closer = new AbandonedAnswerCloser($connection, new NullLogger());

// Una petición anterior del mismo worker, que terminó bien.
$closer->watch('respuesta-1');
$closer->release();

$closer->watch('respuesta-2');
try {
    if ('fatal' === ($argv[1] ?? null)) {
        set_time_limit(1);
        $startedAt = hrtime(true);
        while (hrtime(true) - $startedAt < 10_000_000_000) {
            usleep(10_000);
        }
    }
} finally {
    echo "finally\n";
    $closer->release();
}
