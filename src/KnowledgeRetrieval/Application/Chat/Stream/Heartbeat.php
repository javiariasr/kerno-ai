<?php

declare(strict_types=1);

namespace App\KnowledgeRetrieval\Application\Chat\Stream;

/**
 * El modelo sigue trabajando. Quien lo recibe debe escribir algo al navegador:
 * solo así detecta PHP que se ha desconectado.
 */
final readonly class Heartbeat implements ChatEvent
{
}
