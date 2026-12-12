<?php

declare(strict_types=1);

namespace App\KnowledgeRetrieval\Infrastructure\Ui;

use App\KnowledgeRetrieval\Application\Chat\SourceView;
use App\KnowledgeRetrieval\Application\Chat\Stream\AnswerDiscarded;
use App\KnowledgeRetrieval\Application\Chat\Stream\AnswerFailed;
use App\KnowledgeRetrieval\Application\Chat\Stream\AnswerFinished;
use App\KnowledgeRetrieval\Application\Chat\Stream\AnswerStarted;
use App\KnowledgeRetrieval\Application\Chat\Stream\AnswerText;
use App\KnowledgeRetrieval\Application\Chat\Stream\ChatEvent;
use App\KnowledgeRetrieval\Application\Chat\Stream\Heartbeat;
use App\KnowledgeRetrieval\Application\Chat\Stream\SourcesFound;
use App\KnowledgeRetrieval\Domain\Conversation\MessageStatus;
use Symfony\Component\HttpFoundation\ServerEvent;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Twig\Environment;

/**
 * Traduce los eventos del chat a SSE: start, sources, token y, al final, done
 * o error. Las fuentes y la respuesta viajan como HTML de las mismas
 * plantillas que pintan el historial, así que se escapan en un solo sitio;
 * token es texto sin validar y el navegador lo muestra como texto plano.
 */
final readonly class ChatEventPresenter
{
    public function __construct(
        private Environment $twig,
        private UrlGeneratorInterface $urls,
    ) {
    }

    /**
     * @param iterable<ChatEvent> $events
     *
     * @return \Generator<int, ServerEvent, void, void>
     */
    public function present(iterable $events): \Generator
    {
        $lexicalOnly = false;
        foreach ($events as $event) {
            if ($event instanceof SourcesFound) {
                $lexicalOnly = $event->lexicalOnly;
            }

            yield match (true) {
                $event instanceof AnswerStarted => self::event('start', [
                    'conversationId' => $event->conversationId,
                    'title' => $event->conversationTitle,
                    'url' => $this->urls->generate('chat_show', ['id' => $event->conversationId]),
                ]),
                $event instanceof SourcesFound => self::event('sources', [
                    'count' => \count($event->sources),
                    'lexicalOnly' => $event->lexicalOnly,
                    'html' => $this->twig->render('@KnowledgeRetrieval/chat/_sources.html.twig', [
                        'sources' => $event->sources,
                        'title' => 'Fuentes encontradas',
                        'is_open' => false,
                    ]),
                ]),
                $event instanceof AnswerText => self::event('token', ['text' => $event->text]),
                $event instanceof Heartbeat => new ServerEvent('', comment: 'ping'),
                $event instanceof AnswerFinished => self::event('done', [
                    'status' => $event->status->value,
                    'html' => $this->answer($event->status, $event->html, $event->citations, $lexicalOnly, $event->isTruncated),
                ]),
                $event instanceof AnswerFailed => self::event('error', [
                    'reason' => $event->reason->value,
                    'html' => $this->answer(MessageStatus::Failed, '', $event->sources, $lexicalOnly, failure: ChatLabels::failure($event->reason)),
                ]),
                $event instanceof AnswerDiscarded => self::event('error', [
                    'reason' => 'discarded',
                    'message' => 'La respuesta no se ha guardado porque la conversación se ha borrado o la respuesta ha caducado.',
                ]),
                default => throw new \LogicException(\sprintf('Evento no admitido: %s.', $event::class)),
            };
        }
    }

    public function internalError(): ServerEvent
    {
        return self::event('error', ['reason' => 'internal', 'message' => 'Se ha producido un error al responder.']);
    }

    /**
     * @param list<SourceView> $sources
     */
    private function answer(MessageStatus $status, string $html, array $sources, bool $lexicalOnly, bool $isTruncated = false, ?string $failure = null): string
    {
        return $this->twig->render('@KnowledgeRetrieval/chat/_answer.html.twig', [
            'status' => $status->value,
            'html' => $html,
            'sources' => $sources,
            'lexical_only' => $lexicalOnly,
            'is_truncated' => $isTruncated,
            'failure' => $failure,
        ]);
    }

    /**
     * @param array<string, string|int|bool> $data
     */
    private static function event(string $type, array $data): ServerEvent
    {
        return new ServerEvent(json_encode($data, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_INVALID_UTF8_SUBSTITUTE), $type);
    }
}
