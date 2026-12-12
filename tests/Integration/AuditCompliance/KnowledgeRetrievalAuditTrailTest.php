<?php

declare(strict_types=1);

namespace App\Tests\Integration\AuditCompliance;

use App\AuditCompliance\Application\KnowledgeRetrievalAuditSubscriber;
use App\AuditCompliance\Domain\AuditLogRepository;
use App\KnowledgeRetrieval\Application\Chat\Stream\AnswerStarted;
use App\KnowledgeRetrieval\Application\Chat\Stream\AnswerText;
use App\KnowledgeRetrieval\Application\Chat\Stream\ChatEvent;
use App\KnowledgeRetrieval\Application\Conversation\DeleteConversation;
use App\KnowledgeRetrieval\Application\Event\KnowledgeAnswered;
use App\KnowledgeRetrieval\Application\Event\KnowledgeQueried;
use App\KnowledgeRetrieval\Domain\Completion\AbortSignal;
use App\KnowledgeRetrieval\Domain\Completion\Exception\ChatModelUnavailable;
use App\Shared\Application\Id\IdGenerator;
use App\Tests\Integration\KnowledgeRetrieval\ChatTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Dotenv\Dotenv;

/**
 * Cada evento del chat (Hito 3) deja sus filas exactas en audit_logs, y
 * ninguna contiene texto de los documentos, de la respuesta ni, salvo que se
 * active, de la pregunta.
 */
final class KnowledgeRetrievalAuditTrailTest extends ChatTestCase
{
    private const string INSTALLATION = 'La instalación del plan Avanzado se factura aparte.';
    private const string SERVER = 'El servidor del plan Avanzado está en Zaragoza.';

    /** @var array{env: mixed, server: mixed} */
    private array $storeQuestion;

    protected function setUp(): void
    {
        $this->storeQuestion = ['env' => $_ENV['CHAT_AUDIT_STORE_QUESTION'] ?? null, 'server' => $_SERVER['CHAT_AUDIT_STORE_QUESTION'] ?? null];
        parent::setUp();
        // Comercial: dos fragmentos del mismo documento. Técnico: uno de otro.
        $this->index([
            ['content' => self::FEE, 'similarity' => 0.9],
            ['content' => self::INSTALLATION, 'similarity' => 0.85],
        ], fileName: 'Tarifas.pdf');
        $this->index([['content' => self::SERVER, 'similarity' => 0.8]], self::OTHER_DOC, self::TECHNICAL, 'Servidores.pdf');
    }

    protected function tearDown(): void
    {
        $_ENV['CHAT_AUDIT_STORE_QUESTION'] = $this->storeQuestion['env'];
        $_SERVER['CHAT_AUDIT_STORE_QUESTION'] = $this->storeQuestion['server'];
        parent::tearDown();
    }

    // KNOWLEDGE_QUERIED

    public function testQueryIsAuditedWithTheHmacOfTheQuestion(): void
    {
        $started = self::started($this->exchange());

        $row = AuditLogRows::single($this->connection, 'KNOWLEDGE_QUERIED');
        self::assertSame([$started->answerId, self::UPLOADER, 'ana@empresa.es'], [$row['resource_id'], $row['user_id'], $row['user_email']]);
        self::assertSame([self::COMMERCIAL, self::TECHNICAL], $row['department_ids_snapshot']);
        $metadata = self::sorted($row['metadata']);
        self::assertIsInt($metadata['retrieval_ms']);
        unset($metadata['retrieval_ms']);
        self::assertSame([
            'conversation_id' => $started->conversationId,
            'department_ids' => [self::COMMERCIAL, self::TECHNICAL],
            'document_ids' => [self::DOC, self::OTHER_DOC],
            'lexical_only' => false,
            'question_hmac' => hash_hmac('sha256', self::QUESTION, self::secret()),
            'source_count' => 3,
            'top_similarity' => 0.9,
        ], $metadata);
    }

    public function testOnlyTheSelectedDepartmentsAreRecordedAsSearched(): void
    {
        $this->exchange(departmentIds: [self::TECHNICAL]);

        $row = AuditLogRows::single($this->connection, 'KNOWLEDGE_QUERIED');
        self::assertSame([self::TECHNICAL], $row['metadata']['department_ids']);
        self::assertSame([self::OTHER_DOC], $row['metadata']['document_ids']);
        // La foto del usuario sí conserva todos los suyos.
        self::assertSame([self::COMMERCIAL, self::TECHNICAL], $row['department_ids_snapshot']);
    }

    // KNOWLEDGE_ANSWERED y DOCUMENT_ACCESSED

    public function testAnswerIsAuditedWithOneAccessPerCitedDocument(): void
    {
        // Cita los dos fragmentos de Tarifas.pdf, uno de ellos dos veces.
        $this->model->willAnswer('Cuesta 520 euros [1], sin instalación [2][1]. Está en Zaragoza [3][8].');

        $started = self::started($this->exchange());

        $row = AuditLogRows::single($this->connection, 'KNOWLEDGE_ANSWERED');
        self::assertSame([$started->answerId, self::UPLOADER], [$row['resource_id'], $row['user_id']]);
        $metadata = self::sorted($row['metadata']);
        self::assertIsInt($metadata['retrieval_ms']);
        unset($metadata['retrieval_ms']);
        self::assertSame([
            'answer_tokens' => 45,
            'citation_count' => 3,
            'conversation_id' => $started->conversationId,
            'failure' => null,
            'generation_ms' => 678,
            'invalid_citation_count' => 1,
            'model' => 'modelo-de-prueba',
            'outcome' => 'completed',
            'prompt_tokens' => 321,
        ], $metadata);

        $accessed = AuditLogRows::all($this->connection, 'DOCUMENT_ACCESSED');
        self::assertSame([self::DOC, self::OTHER_DOC], array_column($accessed, 'resource_id'));
        foreach ([self::COMMERCIAL, self::TECHNICAL] as $i => $department) {
            self::assertSame(self::UPLOADER, $accessed[$i]['user_id']);
            self::assertSame([
                'conversation_id' => $started->conversationId,
                'department_id' => $department,
                'generation' => 1,
                'message_id' => $started->answerId,
            ], self::sorted($accessed[$i]['metadata']));
        }
    }

    public function testRetrievedButNotCitedDocumentIsNotAnAccess(): void
    {
        $this->model->willAnswer('Cuesta 520 euros [1].');

        $this->exchange();

        self::assertSame([self::DOC], array_column(AuditLogRows::all($this->connection, 'DOCUMENT_ACCESSED'), 'resource_id'));
    }

    public function testRefusalIsAuditedWithoutAccesses(): void
    {
        $this->connection->executeStatement('DELETE FROM document_chunks');

        $this->exchange();

        $queried = AuditLogRows::single($this->connection, 'KNOWLEDGE_QUERIED');
        self::assertSame([[], 0, null], [$queried['metadata']['document_ids'], $queried['metadata']['source_count'], $queried['metadata']['top_similarity']]);
        $answered = AuditLogRows::single($this->connection, 'KNOWLEDGE_ANSWERED');
        self::assertSame(['refused', null, 0], [$answered['metadata']['outcome'], $answered['metadata']['model'], $answered['metadata']['citation_count']]);
        self::assertSame([], AuditLogRows::all($this->connection, 'DOCUMENT_ACCESSED'));
    }

    /**
     * La consulta queda registrada aunque el modelo falle: el usuario ya ha
     * recibido las fuentes.
     */
    public function testModelFailureKeepsTheQueryRecord(): void
    {
        $this->model->willAnswer(ChatModelUnavailable::unreachable('http://usuario:clave-interna@ollama:11434'));

        $this->exchange();

        self::assertSame([self::DOC, self::OTHER_DOC], AuditLogRows::single($this->connection, 'KNOWLEDGE_QUERIED')['metadata']['document_ids']);
        $answered = AuditLogRows::single($this->connection, 'KNOWLEDGE_ANSWERED');
        self::assertSame(['failed', 'unreachable'], [$answered['metadata']['outcome'], $answered['metadata']['failure']]);
        self::assertSame([], AuditLogRows::all($this->connection, 'DOCUMENT_ACCESSED'));
        self::assertStringNotContainsString('clave-interna', $this->auditDump());
    }

    public function testInterruptedAnswerRecordsWhatItHadCited(): void
    {
        $this->model->willAnswer('Cuesta 520 euros [1]', ' y está en Zaragoza [3].');
        $signal = new AbortSignal();
        foreach ($this->stream(signal: $signal) as $event) {
            if ($event instanceof AnswerText) {
                $signal->abort();
            }
        }

        self::assertSame('interrupted', AuditLogRows::single($this->connection, 'KNOWLEDGE_ANSWERED')['metadata']['outcome']);
        self::assertSame(self::DOC, AuditLogRows::single($this->connection, 'DOCUMENT_ACCESSED')['resource_id']);
    }

    // CONVERSATION_DELETED

    public function testDeletionIsAuditedAndTheRestOfTheTrailSurvives(): void
    {
        $id = self::started($this->exchange())->conversationId;

        $this->dispatch(new DeleteConversation(self::ana(), $id));

        $row = AuditLogRows::single($this->connection, 'CONVERSATION_DELETED');
        self::assertSame([$id, self::UPLOADER, ['message_count' => 2]], [$row['resource_id'], $row['user_id'], $row['metadata']]);
        self::assertSame(0, $this->fetchInt('SELECT count(*) FROM chat_conversations'));
        self::assertCount(1, AuditLogRows::all($this->connection, 'KNOWLEDGE_QUERIED'));
        self::assertCount(1, AuditLogRows::all($this->connection, 'KNOWLEDGE_ANSWERED'));
    }

    // Qué no llega a audit_logs

    public function testNoTextReachesTheAuditByDefault(): void
    {
        $this->model->willAnswer('Cuesta 520 euros [1], sin instalación [2]. Servidor en Zaragoza [3].');
        $id = self::started($this->exchange())->conversationId;
        $this->exchange('¿Y dónde está el servidor?', $id);
        $this->dispatch(new DeleteConversation(self::ana(), $id));

        $dump = $this->auditDump();

        self::assertStringContainsString(hash_hmac('sha256', '¿Y dónde está el servidor?', self::secret()), $dump);
        $forbidden = [
            'pregunta' => self::QUESTION,
            'parte de la pregunta' => 'cuesta',
            'pregunta de seguimiento' => 'servidor',
            'fragmento' => self::FEE,
            'otro fragmento' => self::INSTALLATION,
            'respuesta' => 'sin instalación',
            'dato del documento' => 'Zaragoza',
            'título' => 'Tarifas',
            'prompt' => 'asistente documental',
            'delimitador del prompt' => 'DOC_CONTEXT',
            'clave del HMAC' => self::secret(),
        ];
        foreach ($forbidden as $what => $text) {
            self::assertStringNotContainsStringIgnoringCase($text, $dump, $what);
        }
        foreach (AuditLogRows::all($this->connection) as $row) {
            self::assertArrayNotHasKey('question', $row['metadata']);
        }
    }

    public function testQuestionIsStoredOnlyWhenEnabled(): void
    {
        $_ENV['CHAT_AUDIT_STORE_QUESTION'] = $_SERVER['CHAT_AUDIT_STORE_QUESTION'] = 'true';

        $this->exchange();

        $metadata = AuditLogRows::single($this->connection, 'KNOWLEDGE_QUERIED')['metadata'];
        self::assertSame(self::QUESTION, $metadata['question']);
        self::assertSame(hash_hmac('sha256', self::QUESTION, self::secret()), $metadata['question_hmac']);
        // Solo la pregunta: los documentos y la respuesta siguen fuera.
        self::assertStringNotContainsString(self::FEE, $this->auditDump());
        self::assertStringNotContainsString('al mes [1]', $this->auditDump());
    }

    public function testQuestionIsNotStoredInTheDefaultConfiguration(): void
    {
        foreach (['.env', '.env.test'] as $file) {
            $path = \dirname(__DIR__, 3).'/'.$file;
            self::assertSame('false', (new Dotenv())->parse((string) file_get_contents($path), $path)['CHAT_AUDIT_STORE_QUESTION'] ?? null, $file);
        }
    }

    #[DataProvider('uselessSecrets')]
    public function testRefusesToWorkWithoutItsOwnSecret(string $secret): void
    {
        $this->expectException(\LogicException::class);

        new KnowledgeRetrievalAuditSubscriber(self::createStub(AuditLogRepository::class), self::createStub(IdGenerator::class), $secret, false);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function uselessSecrets(): iterable
    {
        yield 'vacío' => [''];
        yield 'el de ejemplo de .env' => ['change-me-in-env-local'];
    }

    // Misma transacción que lo auditado

    /**
     * EventRecorder falla después de que el auditor haya escrito: su fila se
     * debe deshacer con lo demás.
     */
    public function testAuditRowsAreUndoneWithTheOperation(): void
    {
        $this->events->failOn(KnowledgeAnswered::class);
        $this->exchangeExpectingFailure();
        self::assertCount(1, AuditLogRows::all($this->connection, 'KNOWLEDGE_QUERIED'));
        self::assertSame([], AuditLogRows::all($this->connection, 'KNOWLEDGE_ANSWERED'));
        self::assertSame([], AuditLogRows::all($this->connection, 'DOCUMENT_ACCESSED'));

        $this->events->failOn(KnowledgeQueried::class);
        $this->exchangeExpectingFailure();
        self::assertCount(1, AuditLogRows::all($this->connection, 'KNOWLEDGE_QUERIED'));
    }

    private function exchangeExpectingFailure(): void
    {
        try {
            $this->exchange();
            self::fail('El error debe llegar a quien llama.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('Fallo simulado', $e->getMessage());
        }
    }

    private function auditDump(): string
    {
        $rows = AuditLogRows::all($this->connection);
        self::assertNotSame([], $rows);

        return json_encode($rows, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);
    }

    /**
     * @param list<ChatEvent> $events
     */
    private static function started(array $events): AnswerStarted
    {
        self::assertInstanceOf(AnswerStarted::class, $events[0] ?? null);

        return $events[0];
    }

    private static function secret(): string
    {
        $secret = $_SERVER['APP_SECRET'] ?? null;
        self::assertIsString($secret);
        self::assertNotSame('', $secret);

        return $secret;
    }

    /**
     * jsonb no conserva el orden de las claves.
     *
     * @param array<string, mixed> $metadata
     *
     * @return array<string, mixed>
     */
    private static function sorted(array $metadata): array
    {
        ksort($metadata);

        return $metadata;
    }
}
