<?php

declare(strict_types=1);

namespace App\KnowledgeRetrieval\Infrastructure\Ui\Component;

use App\IdentityAccess\Application\Security\SecurityContextProvider;
use App\KnowledgeRetrieval\Application\Conversation\ConversationPage;
use App\KnowledgeRetrieval\Application\Conversation\ListConversations;
use App\KnowledgeRetrieval\Infrastructure\Ui\Controller\ChatStreamController;
use App\Shared\Application\Bus\QueryBus;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveAction;
use Symfony\UX\LiveComponent\Attribute\LiveArg;
use Symfony\UX\LiveComponent\Attribute\LiveProp;
use Symfony\UX\LiveComponent\DefaultActionTrait;

/**
 * Historial de conversaciones del usuario. chat_stream_controller.js lo
 * refresca cuando empieza una respuesta.
 */
#[AsLiveComponent(route: 'chat_ux_live_component')]
#[IsGranted('ROLE_USER')]
final class ConversationSidebar
{
    use DefaultActionTrait;

    public const int PER_PAGE = 30;

    #[LiveProp(writable: true, onUpdated: 'resetPage')]
    public string $query = '';

    /** Conversación abierta: solo sirve para resaltarla y para volver a ella. */
    #[LiveProp(writable: true)]
    public string $currentId = '';

    #[LiveProp(writable: true)]
    public int $page = 1;

    public function __construct(
        private readonly QueryBus $queries,
        private readonly SecurityContextProvider $security,
    ) {
    }

    public function resetPage(): void
    {
        $this->page = 1;
    }

    public function getConversations(): ConversationPage
    {
        return $this->queries->ask(new ListConversations($this->security->current(), $this->page, self::PER_PAGE, $this->query));
    }

    public function getCsrfTokenId(): string
    {
        return ChatStreamController::CSRF_TOKEN_ID;
    }

    #[LiveAction]
    public function goToPage(#[LiveArg] int $page): void
    {
        $this->page = max(1, $page);
    }
}
