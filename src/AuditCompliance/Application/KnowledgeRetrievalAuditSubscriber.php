<?php

declare(strict_types=1);

namespace App\AuditCompliance\Application;

use App\AuditCompliance\Domain\ActionType;
use App\AuditCompliance\Domain\Actor;
use App\AuditCompliance\Domain\AuditEventId;
use App\AuditCompliance\Domain\AuditLog;
use App\AuditCompliance\Domain\AuditLogRepository;
use App\IdentityAccess\Application\Security\SecurityContext;
use App\KnowledgeRetrieval\Application\Event\ConversationDeleted;
use App\KnowledgeRetrieval\Application\Event\KnowledgeAnswered;
use App\KnowledgeRetrieval\Application\Event\KnowledgeQueried;
use App\Shared\Application\Id\IdGenerator;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Registros de auditoría del chat (D39). Como los demás auditores, corre
 * dentro de la transacción que publica el evento: si no se puede escribir el
 * registro, el usuario no recibe las fuentes ni se guarda la respuesta.
 *
 * resource_id es la respuesta (message_id) en las consultas y respuestas, el
 * documento en los accesos y la conversación en los borrados.
 *
 * audit_logs no se puede modificar ni borrar, así que nada de lo que se
 * escribe aquí se podría suprimir después: no guarda la respuesta, los
 * fragmentos ni los títulos de los documentos, y de la pregunta solo guarda
 * un HMAC. El HMAC permite comprobar si se hizo una pregunta concreta, pero
 * no leerla; un hash sin clave se podría deshacer probando preguntas
 * probables. Cambiar APP_SECRET impide comparar con los registros anteriores.
 */
final readonly class KnowledgeRetrievalAuditSubscriber
{
    /** Valor de ejemplo de APP_SECRET en .env: está en el repositorio, así que no protege nada. */
    private const string PLACEHOLDER_SECRET = 'change-me-in-env-local';

    /**
     * @param string $questionSecret clave del HMAC
     * @param bool   $storeQuestion  guardar además el texto de la pregunta
     */
    public function __construct(
        private AuditLogRepository $auditLog,
        private IdGenerator $ids,
        #[\SensitiveParameter]
        private string $questionSecret,
        private bool $storeQuestion,
    ) {
        if (\in_array($questionSecret, ['', self::PLACEHOLDER_SECRET], true)) {
            throw new \LogicException('APP_SECRET no está configurado: sin una clave propia, el HMAC de las preguntas auditadas se podría deshacer.');
        }
    }

    #[AsMessageHandler(bus: 'event.bus')]
    public function onKnowledgeQueried(KnowledgeQueried $event): void
    {
        $metadata = [
            'conversation_id' => $event->conversationId,
            'department_ids' => $event->searchedDepartmentIds,
            'document_ids' => $event->documentIds,
            'source_count' => $event->sourceCount,
            'top_similarity' => null === $event->topSimilarity ? null : round($event->topSimilarity, 4),
            'lexical_only' => $event->lexicalOnly,
            'retrieval_ms' => $event->retrievalMs,
            'question_hmac' => hash_hmac('sha256', $event->question, $this->questionSecret),
        ];
        if ($this->storeQuestion) {
            $metadata['question'] = $event->question;
        }

        $this->record($event->occurredAt, $event->actor, ActionType::KnowledgeQueried, $event->messageId, $metadata);
    }

    #[AsMessageHandler(bus: 'event.bus')]
    public function onKnowledgeAnswered(KnowledgeAnswered $event): void
    {
        $this->record($event->occurredAt, $event->actor, ActionType::KnowledgeAnswered, $event->messageId, [
            'conversation_id' => $event->conversationId,
            'outcome' => $event->outcome,
            'failure' => $event->failure,
            'model' => $event->model,
            'citation_count' => $event->citationCount,
            'invalid_citation_count' => $event->invalidCitations,
            'retrieval_ms' => $event->retrievalMs,
            'generation_ms' => $event->generationMs,
            'prompt_tokens' => $event->promptTokens,
            'answer_tokens' => $event->answerTokens,
        ]);

        foreach ($event->citedDocuments as $document) {
            $this->record($event->occurredAt, $event->actor, ActionType::DocumentAccessed, $document->documentId, [
                'department_id' => $document->departmentId,
                'generation' => $document->generation,
                'conversation_id' => $event->conversationId,
                'message_id' => $event->messageId,
            ]);
        }
    }

    #[AsMessageHandler(bus: 'event.bus')]
    public function onConversationDeleted(ConversationDeleted $event): void
    {
        $this->record($event->occurredAt, $event->actor, ActionType::ConversationDeleted, $event->conversationId, [
            'message_count' => $event->messageCount,
        ]);
    }

    /**
     * @param array<string, mixed> $metadata
     */
    private function record(\DateTimeImmutable $occurredAt, SecurityContext $actor, ActionType $action, string $resourceId, array $metadata): void
    {
        $this->auditLog->append(AuditLog::record(
            new AuditEventId($this->ids->next()),
            $occurredAt,
            Actor::user($actor->userId, $actor->email, $actor->departmentIds),
            $action,
            $resourceId,
            $metadata,
        ));
    }
}
