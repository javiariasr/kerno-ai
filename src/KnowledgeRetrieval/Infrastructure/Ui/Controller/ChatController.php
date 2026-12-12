<?php

declare(strict_types=1);

namespace App\KnowledgeRetrieval\Infrastructure\Ui\Controller;

use App\IdentityAccess\Application\Department\DepartmentReadModel;
use App\IdentityAccess\Application\Department\View\DepartmentView;
use App\IdentityAccess\Application\Security\SecurityContext;
use App\KnowledgeRetrieval\Application\Conversation\ConversationView;
use App\KnowledgeRetrieval\Application\Conversation\DeleteConversation;
use App\KnowledgeRetrieval\Application\Conversation\GetConversation;
use App\KnowledgeRetrieval\Domain\Conversation\Exception\ConversationNotFound;
use App\KnowledgeRetrieval\Domain\Search\SearchQuery;
use App\Shared\Application\Bus\CommandBus;
use App\Shared\Application\Bus\QueryBus;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Uid\Uuid;

/**
 * Conversaciones del usuario. La de otro responde 404 para cualquier rol,
 * ROLE_ADMIN incluido (D38).
 */
#[Route('/chat')]
final class ChatController extends AbstractController
{
    public function __construct(
        private readonly CommandBus $commands,
        private readonly QueryBus $queries,
        private readonly DepartmentReadModel $departments,
    ) {
    }

    #[Route('', name: 'chat_index', methods: ['GET'])]
    public function index(SecurityContext $actor): Response
    {
        return $this->page($actor, null);
    }

    #[Route('/{id}', name: 'chat_show', requirements: ['id' => Requirement::UUID], methods: ['GET'])]
    public function show(SecurityContext $actor, string $id): Response
    {
        try {
            return $this->page($actor, $this->queries->ask(new GetConversation($actor, $id)));
        } catch (ConversationNotFound $e) {
            throw $this->createNotFoundException('Conversación no encontrada.', $e);
        }
    }

    #[Route('/{id}/delete', name: 'chat_delete', requirements: ['id' => Requirement::UUID], methods: ['POST'])]
    public function delete(Request $request, SecurityContext $actor, string $id): Response
    {
        if (!$this->isCsrfTokenValid(ChatStreamController::CSRF_TOKEN_ID, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Token CSRF no válido.');
        }

        try {
            $this->commands->dispatch(new DeleteConversation($actor, $id));
        } catch (ConversationNotFound $e) {
            throw $this->createNotFoundException('Conversación no encontrada.', $e);
        }
        $this->addFlash('success', 'Conversación borrada.');

        // Si se borra otra desde el historial, sigue en la que estaba.
        $current = $request->request->getString('current');
        if ($current !== $id && Uuid::isValid($current)) {
            return $this->redirectToRoute('chat_show', ['id' => $current], Response::HTTP_SEE_OTHER);
        }

        return $this->redirectToRoute('chat_index', status: Response::HTTP_SEE_OTHER);
    }

    private function page(SecurityContext $actor, ?ConversationView $conversation): Response
    {
        return $this->render('@KnowledgeRetrieval/chat/index.html.twig', [
            'conversation' => $conversation,
            'departments' => $this->departmentsOf($actor),
            'csrf_token_id' => ChatStreamController::CSRF_TOKEN_ID,
            'max_length' => SearchQuery::MAX_LENGTH,
        ]);
    }

    /**
     * @return list<DepartmentView> ordenados por nombre
     */
    private function departmentsOf(SecurityContext $actor): array
    {
        $views = array_values(array_filter(array_map($this->departments->byId(...), $actor->authorizedDepartmentIds())));
        usort($views, static fn (DepartmentView $a, DepartmentView $b): int => strcoll($a->name, $b->name));

        return $views;
    }
}
