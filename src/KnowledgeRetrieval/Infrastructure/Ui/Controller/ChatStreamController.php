<?php

declare(strict_types=1);

namespace App\KnowledgeRetrieval\Infrastructure\Ui\Controller;

use App\IdentityAccess\Application\Security\Exception\AccessDenied;
use App\IdentityAccess\Application\Security\SecurityContext;
use App\KnowledgeRetrieval\Application\Chat\AskQuestion;
use App\KnowledgeRetrieval\Application\Chat\ChatOrchestrator;
use App\KnowledgeRetrieval\Application\Chat\Stream\AnswerStarted;
use App\KnowledgeRetrieval\Application\Chat\Stream\ChatEvent;
use App\KnowledgeRetrieval\Domain\Completion\AbortSignal;
use App\KnowledgeRetrieval\Domain\Conversation\Exception\AnswerInProgress;
use App\KnowledgeRetrieval\Domain\Conversation\Exception\ConversationNotFound;
use App\KnowledgeRetrieval\Domain\Search\Exception\InvalidSearchQuery;
use App\KnowledgeRetrieval\Infrastructure\Ui\AbandonedAnswerCloser;
use App\KnowledgeRetrieval\Infrastructure\Ui\ChatEventPresenter;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\HttpFoundation\EventStreamResponse;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

/**
 * Pregunta al chat y entrega la respuesta según se genera (D37). Los errores
 * anteriores a la respuesta son JSON con su código HTTP; los posteriores, un
 * evento error. Profiler: DisableProfilerOnChatStream.
 */
final readonly class ChatStreamController
{
    public const string CSRF_TOKEN_ID = 'chat';
    public const string CSRF_HEADER = 'X-CSRF-Token';

    /**
     * Margen para la búsqueda y para guardar la respuesta, además de lo que
     * ChatOrchestrator deja generar. Solo se alcanza si algo se cuelga.
     */
    private const int MAX_SECONDS = ChatOrchestrator::MAX_GENERATION_SECONDS + 60;

    public function __construct(
        private ChatOrchestrator $chat,
        private ChatEventPresenter $presenter,
        private AbandonedAnswerCloser $closer,
        private CsrfTokenManagerInterface $csrf,
        #[Target('chat_stream')]
        private RateLimiterFactoryInterface $limiter,
        private LoggerInterface $logger,
    ) {
    }

    #[Route('/chat/stream', name: 'chat_stream', methods: ['POST'])]
    public function __invoke(
        Request $request,
        SecurityContext $actor,
        #[MapRequestPayload(acceptFormat: 'json')]
        ChatStreamRequest $payload,
    ): Response {
        if (!$this->csrf->isTokenValid(new CsrfToken(self::CSRF_TOKEN_ID, $request->headers->get(self::CSRF_HEADER)))) {
            return self::error(Response::HTTP_FORBIDDEN, 'invalid_csrf_token', 'La página ha caducado. Recárgala para seguir preguntando.');
        }

        $limit = $this->limiter->create($actor->userId)->consume();
        if (!$limit->isAccepted()) {
            $seconds = max(1, $limit->getRetryAfter()->getTimestamp() - time());

            return self::error(
                Response::HTTP_TOO_MANY_REQUESTS,
                'rate_limited',
                \sprintf('Has hecho demasiadas preguntas seguidas. Espera %d segundos.', $seconds),
                ['Retry-After' => (string) $seconds],
            );
        }

        $signal = new AbortSignal();
        try {
            $events = $this->chat->ask(new AskQuestion(
                $actor,
                $payload->question,
                $payload->conversationId,
                null === $payload->departmentId ? null : [$payload->departmentId],
            ), $signal);
        } catch (InvalidSearchQuery) {
            return self::error(Response::HTTP_UNPROCESSABLE_ENTITY, 'invalid_question', 'La pregunta no es válida.');
        } catch (AccessDenied) {
            return self::error(Response::HTTP_FORBIDDEN, 'department_not_authorized', 'No tienes acceso a ese departamento.');
        } catch (ConversationNotFound) {
            return self::error(Response::HTTP_NOT_FOUND, 'conversation_not_found', 'La conversación no existe.');
        } catch (AnswerInProgress $e) {
            return self::error(Response::HTTP_CONFLICT, 'answer_in_progress', $e->getMessage());
        }

        // El archivo de sesión queda bloqueado mientras está abierta: sin
        // esto, las demás pestañas del usuario esperarían a la respuesta.
        $request->getSession()->save();

        return new EventStreamResponse(function (EventStreamResponse $response) use ($events, $signal): void {
            // Por defecto, FrankenPHP corta la petición a los 30 segundos de
            // reloj, y un modelo sin GPU tarda más en leer el prompt. En modo
            // worker el cambio se conservaría en las peticiones siguientes.
            $previousLimit = (int) \ini_get('max_execution_time');
            set_time_limit(self::MAX_SECONDS);
            try {
                $this->send($response, $this->watched($events), $signal);
            } finally {
                $this->closer->release();
                set_time_limit($previousLimit);
            }
        });
    }

    /**
     * @param iterable<ChatEvent> $events
     *
     * @return \Generator<int, ChatEvent, void, void>
     */
    private function watched(iterable $events): \Generator
    {
        foreach ($events as $event) {
            if ($event instanceof AnswerStarted) {
                $this->closer->watch($event->answerId);
            }
            yield $event;
        }
    }

    /**
     * No devuelve los eventos a EventStreamResponse porque, al perder la
     * conexión, dejaría de iterar: hay que llegar al final para guardar la
     * respuesta como interrumpida. PHP solo detecta el corte después de
     * escribir, y por eso cada latido también se envía.
     *
     * @param iterable<ChatEvent> $events
     */
    private function send(EventStreamResponse $response, iterable $events, AbortSignal $signal): void
    {
        try {
            foreach ($this->presenter->present($events) as $event) {
                if ($signal->isAborted()) {
                    continue;
                }
                $response->sendEvent($event);
                if (0 !== connection_aborted()) {
                    $signal->abort();
                }
            }
        } catch (\Throwable $e) {
            // Con el 200 ya enviado no se puede responder con otro código.
            $this->logger->error('Error al responder en el chat.', ['exception' => $e]);
            $response->sendEvent($this->presenter->internalError());
        }
    }

    /**
     * @param array<string, string> $headers
     */
    private static function error(int $status, string $code, string $message, array $headers = []): JsonResponse
    {
        return new JsonResponse(['error' => $code, 'message' => $message], $status, $headers);
    }
}
