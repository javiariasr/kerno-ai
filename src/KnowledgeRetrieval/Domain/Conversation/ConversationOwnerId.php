<?php

declare(strict_types=1);

namespace App\KnowledgeRetrieval\Domain\Conversation;

use App\Shared\Domain\ValueObject\Uuid;

/**
 * Usuario dueño de la conversación, el único que puede leerla. Es el id de un
 * usuario de IdentityAccess, que Domain no puede importar.
 */
final readonly class ConversationOwnerId extends Uuid
{
}
