<?php

declare(strict_types=1);

namespace App\Tests\Functional\DocumentIngestion;

use App\DocumentIngestion\Domain\Extraction\Exception\ExtractionFailed;
use App\DocumentIngestion\Infrastructure\Messenger\MessengerDocumentProcessingQueue;
use App\IdentityAccess\Application\User\Command\RegisterUser;
use App\Tests\Functional\IdentityAccess\Admin\AdminWebTestCase;
use App\Tests\Integration\AuditCompliance\AuditLogRows;
use App\Tests\Support\DocumentIngestion\DoclingFixture;
use App\Tests\Support\DocumentIngestion\FakeDocumentExtractor;
use App\Tests\Support\DocumentIngestion\RecordingDocumentProcessingQueue;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * Criterios de aceptación del Hito 2A (docs/hitos/hito_2_pipeline_de_ingesta_documental.md),
 * de principio a fin sobre PostgreSQL: subida desde /documents, procesamiento
 * con messenger:consume, fragmentos en document_chunks, deduplicación,
 * reprocesado, borrado, aislamiento por departamento y auditoría.
 *
 * Docling y Ollama se sustituyen por dobles: el extractor devuelve las
 * respuestas grabadas de Docling para cada formato (tests/Fixtures/Docling),
 * pasadas por el mapper real, y el generador de embeddings, vectores
 * deterministas de 768 dimensiones.
 */
final class Hito2AAcceptanceTest extends AdminWebTestCase
{
    private const string CARLOS = '019b0a3c-0000-7000-8000-0000000000a3';

    /** Ficheros de tests/Fixtures/Docling/source. */
    private const array FILES = ['propuesta-texto.pdf', 'procedimiento.docx', 'tarifas.xlsx', 'presentacion.pptx'];

    /** Formato => respuesta grabada de Docling para ese fichero. */
    private const array DOCLING = ['pdf' => 'pdf-texto', 'docx' => 'docx', 'xlsx' => 'xlsx', 'pptx' => 'pptx'];

    private string $workDir;
    private int $forwarded = 0;

    protected function setUp(): void
    {
        parent::setUp();
        // Los dobles del almacenamiento y la cola viven en memoria.
        $this->client->disableReboot();
        $this->workDir = sys_get_temp_dir().'/kerno-hito2a-'.bin2hex(random_bytes(6));
        mkdir($this->workDir);

        $this->dispatch(new RegisterUser(self::admin(), self::CARLOS, 'carlos@empresa.es', 'Carlos', 'ROLE_MANAGER', self::PASSWORD, [self::COM]));
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->workDir.'/*') ?: []);
        @rmdir($this->workDir);
        parent::tearDown();
    }

    public function testHito2AFromUploadToAudit(): void
    {
        self::assertSame(0, $this->number('SELECT count(*) FROM documents'), 'Se parte sin documentos.');

        // 1. Un responsable de Comercial sube los cuatro formatos a la vez.
        $this->logInAs('carlos@empresa.es');
        $this->upload(self::COM, self::FILES);
        self::assertResponseRedirects('/documents', 303);
        $crawler = $this->client->followRedirect();
        self::assertSame(['pending', 'pending', 'pending', 'pending'], $this->rowStatuses($crawler));
        self::assertSame('delay(3000)|$render', $crawler->filter('[data-controller~=live]')->attr('data-poll'));
        $ids = $this->documentIds(self::COM);
        self::assertCount(4, $ids);

        // 2. El worker los procesa con messenger:consume.
        for ($i = 0; $i < 4; ++$i) {
            $this->consume();
        }
        self::assertSame(0, $this->transport()->getMessageCount());
        foreach ($ids as $fileName => $id) {
            self::assertSame('indexed', $this->documentStatus($id), $fileName);
            $this->assertChunksAreIndexed($id, $fileName);
        }
        $crawler = $this->client->request('GET', '/documents');
        self::assertSame(['indexed', 'indexed', 'indexed', 'indexed'], $this->rowStatuses($crawler));
        self::assertNull($crawler->filter('[data-controller~=live]')->attr('data-poll'), 'Sin documentos en curso no se sondea.');

        $pdf = $ids['propuesta-texto.pdf'];
        $crawler = $this->client->request('GET', '/documents/'.$pdf);
        self::assertResponseIsSuccessful();
        self::assertSame((string) $this->number('SELECT chunk_count FROM documents WHERE id = ?', [$pdf]), $crawler->filter('[data-test=chunks]')->text());
        self::assertSame(hash_file('sha256', $this->fixturePath('propuesta-texto.pdf')), $crawler->filter('[data-test=hash]')->text());
        $this->client->request('GET', '/documents/'.$ids['procedimiento.docx'].'/download');
        self::assertSame(file_get_contents($this->fixturePath('procedimiento.docx')), $this->client->getInternalResponse()->getContent());

        // 3. Deduplicación: el mismo archivo en el mismo departamento se
        // rechaza y enlaza al existente, sin filas ni fragmentos nuevos.
        $chunksBefore = $this->number('SELECT count(*) FROM document_chunks');
        $this->upload(self::COM, ['propuesta-texto.pdf'], 'Propuesta (copia).pdf');
        self::assertResponseRedirects('/documents', 303);
        $duplicate = $this->client->followRedirect()->filter('[data-test=duplicate]');
        self::assertCount(1, $duplicate);
        self::assertSame('/documents/'.$pdf, $duplicate->filter('a')->attr('href'));
        self::assertSame(4, $this->number('SELECT count(*) FROM documents'));
        self::assertSame($chunksBefore, $this->number('SELECT count(*) FROM document_chunks'));
        self::assertSame(0, $this->pendingMessages());

        // 4. Aislamiento: Ana (ROLE_USER, Comercial) ve y descarga, pero no
        // sube, reprocesa ni borra.
        $this->switchTo('ana@empresa.es');
        self::assertCount(4, $this->client->request('GET', '/documents')->filter('[data-test=document-row]'));
        $this->client->request('GET', '/documents/'.$pdf.'/download');
        self::assertResponseIsSuccessful();
        $this->client->request('GET', '/documents/upload');
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', '/documents/'.$pdf.'/reprocess', ['_token' => 'x']);
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', '/documents/'.$pdf.'/delete', ['_token' => 'x']);
        self::assertResponseStatusCodeSame(403);

        // Un administrador sin Comercial no los ve ni llega a ellos, y no
        // puede subir a Comercial.
        $this->switchTo('admin@empresa.es');
        $crawler = $this->client->request('GET', '/documents');
        self::assertCount(1, $crawler->filter('[data-test=empty]'));
        foreach ($ids as $id) {
            self::assertStringNotContainsString($id, (string) $this->client->getResponse()->getContent());
            $this->client->request('GET', '/documents/'.$id);
            self::assertResponseStatusCodeSame(404);
            $this->client->request('GET', '/documents/'.$id.'/download');
            self::assertResponseStatusCodeSame(404);
            $this->client->request('POST', '/documents/'.$id.'/reprocess', ['_token' => 'x']);
            self::assertResponseStatusCodeSame(404);
            $this->client->request('POST', '/documents/'.$id.'/delete', ['_token' => 'x']);
            self::assertResponseStatusCodeSame(404);
        }
        $this->upload(self::COM, ['tarifas.xlsx'], 'Intruso.xlsx');
        self::assertResponseStatusCodeSame(422);
        self::assertSame(0, $this->number("SELECT count(*) FROM documents WHERE original_filename = 'Intruso.xlsx'"));
        self::assertSame(0, $this->pendingMessages());

        // 5. El mismo archivo en otro departamento es una copia independiente.
        $this->switchTo('marta@empresa.es');
        $this->upload(self::DIR, ['propuesta-texto.pdf'], 'Propuesta para dirección.pdf');
        self::assertResponseRedirects('/documents', 303);
        $dirCopy = $this->documentIds(self::DIR)['Propuesta para dirección.pdf'];
        $this->consume();
        self::assertSame('indexed', $this->documentStatus($dirCopy));
        self::assertSame(
            $this->number('SELECT count(*) FROM document_chunks WHERE document_id = ?', [$pdf]),
            $this->number('SELECT count(*) FROM document_chunks WHERE document_id = ? AND department_id = ?', [$dirCopy, self::DIR]),
        );
        self::assertSame(['Propuesta para dirección.pdf'], array_keys($this->documentIds(self::DIR)));
        $crawler = $this->client->request('GET', '/documents');
        self::assertCount(1, $crawler->filter('[data-test=document-row]'), 'Marta solo ve la copia de Dirección.');

        // 6. Reprocesado: un fallo permanente deja el documento en failed;
        // el siguiente reprocesado reemplaza sus fragmentos sin duplicarlos.
        $this->switchTo('carlos@empresa.es');
        $pdfChunks = $this->number('SELECT count(*) FROM document_chunks WHERE document_id = ?', [$pdf]);
        $this->reprocess($pdf);
        self::assertSame(2, $this->number('SELECT generation FROM documents WHERE id = ?', [$pdf]));
        $this->extractor()->failWith(ExtractionFailed::rejected('HTTP 422: archivo cifrado'));
        $this->consume();
        self::assertSame('failed', $this->documentStatus($pdf));
        $crawler = $this->client->request('GET', '/documents/'.$pdf);
        self::assertStringContainsString('archivo cifrado', $crawler->filter('[data-test=failure]')->text());

        $oldChunkIds = $this->connection()->fetchFirstColumn('SELECT id FROM document_chunks WHERE document_id = ?', [$pdf]);
        $this->reprocess($pdf);
        self::assertSame(3, $this->number('SELECT generation FROM documents WHERE id = ?', [$pdf]));
        $this->consume();
        self::assertSame('indexed', $this->documentStatus($pdf));
        self::assertSame($pdfChunks, $this->number('SELECT count(*) FROM document_chunks WHERE document_id = ?', [$pdf]));
        self::assertSame([], array_intersect($oldChunkIds, $this->connection()->fetchFirstColumn('SELECT id FROM document_chunks WHERE document_id = ?', [$pdf])), 'Los fragmentos se sustituyen, no se acumulan.');
        $this->assertChunksAreIndexed($pdf, 'propuesta-texto.pdf');

        // 7. Borrado: desaparece del listado y sus fragmentos se eliminan.
        $pptx = $ids['presentacion.pptx'];
        $crawler = $this->client->request('GET', '/documents/'.$pptx);
        $this->client->request('POST', '/documents/'.$pptx.'/delete', ['_token' => $crawler->filter('form[action$="/delete"] input[name="_token"]')->attr('value')]);
        self::assertResponseRedirects('/documents', 303);
        self::assertSame('deleted', $this->documentStatus($pptx));
        self::assertSame(0, $this->number('SELECT count(*) FROM document_chunks WHERE document_id = ?', [$pptx]));
        self::assertCount(3, $this->client->followRedirect()->filter('[data-test=document-row]'));

        // 8. Auditoría: cada paso deja su fila con el actor y su foto de
        // departamentos.
        $this->assertAudit('DOCUMENT_UPLOADED', [...array_values($ids), $dirCopy]);
        $this->assertAudit('DOCUMENT_INDEXED', [...array_values($ids), $dirCopy, $pdf]);
        $this->assertAudit('DOCUMENT_REPROCESS_REQUESTED', [$pdf, $pdf]);
        $this->assertAudit('DOCUMENT_INGESTION_FAILED', [$pdf]);
        $this->assertAudit('DOCUMENT_DELETED', [$pptx]);

        $failure = AuditLogRows::single($this->connection(), 'DOCUMENT_INGESTION_FAILED');
        self::assertSame('extraction_failed', $failure['metadata']['failure_reason']);
        self::assertSame(2, $failure['metadata']['generation']);
        $deleted = AuditLogRows::single($this->connection(), 'DOCUMENT_DELETED');
        self::assertSame('presentacion.pptx', $deleted['metadata']['file_name']);
        self::assertGreaterThan(0, $deleted['metadata']['deleted_chunk_count']);
        foreach (AuditLogRows::all($this->connection()) as $row) {
            if (str_starts_with($row['action_type'], 'DOCUMENT_') && $row['resource_id'] === $dirCopy) {
                self::assertSame(self::MARTA, $row['user_id']);
                self::assertSame([self::DIR], $row['department_ids_snapshot']);
            }
        }
    }

    /**
     * Fragmentos con embedding de 768 dimensiones, content_tsv con la ruta
     * de sección en peso A y el contenido en peso B, metadatos de cita y
     * páginas o secciones de la extracción.
     */
    private function assertChunksAreIndexed(string $documentId, string $fileName): void
    {
        $rows = $this->connection()->fetchAllAssociative(
            <<<'SQL'
                SELECT c.chunk_index, c.department_id, c.section_path, c.page_start, c.page_end, c.metadata,
                       vector_dims(c.embedding) AS dims,
                       length(ts_filter(c.content_tsv, '{a}')) AS weight_a,
                       length(ts_filter(c.content_tsv, '{b}')) AS weight_b,
                       d.chunk_count, d.department_id AS document_department
                FROM document_chunks c JOIN documents d ON d.id = c.document_id
                WHERE c.document_id = ? ORDER BY c.chunk_index
                SQL,
            [$documentId],
        );

        self::assertNotEmpty($rows, $fileName);
        self::assertSame(\count($rows), $rows[0]['chunk_count'], $fileName);
        self::assertSame(range(0, \count($rows) - 1), array_column($rows, 'chunk_index'), $fileName);
        $withSection = 0;
        $withPages = 0;
        foreach ($rows as $row) {
            self::assertSame(768, $row['dims'], $fileName);
            self::assertSame($row['document_department'], $row['department_id'], $fileName);
            self::assertGreaterThan(0, $row['weight_b'], $fileName);
            $metadata = json_decode((string) $row['metadata'], true, 512, \JSON_THROW_ON_ERROR);
            \assert(\is_array($metadata));
            self::assertSame($fileName, $metadata['file_name'] ?? null, $fileName);
            self::assertSame(pathinfo($fileName, \PATHINFO_EXTENSION), $metadata['format'] ?? null, $fileName);
            if (null !== $row['section_path'] && '' !== $row['section_path']) {
                ++$withSection;
                self::assertGreaterThan(0, $row['weight_a'], $fileName.': la sección pondera en A.');
            } else {
                self::assertSame(0, $row['weight_a'], $fileName);
            }
            if (null !== $row['page_start']) {
                ++$withPages;
                self::assertGreaterThanOrEqual($row['page_start'], $row['page_end']);
            }
        }
        self::assertGreaterThan(0, $withSection + $withPages, $fileName.': sin sección ni página no hay cita posible.');
    }

    /**
     * @param list<string> $resourceIds en orden de aparición
     */
    private function assertAudit(string $actionType, array $resourceIds): void
    {
        $rows = AuditLogRows::all($this->connection(), $actionType);
        self::assertEqualsCanonicalizing($resourceIds, array_column($rows, 'resource_id'), $actionType);
        foreach ($rows as $row) {
            if ($row['resource_id'] !== null && self::DIR !== $this->connection()->fetchOne('SELECT department_id FROM documents WHERE id = ?', [$row['resource_id']])) {
                self::assertSame(self::CARLOS, $row['user_id'], $actionType);
                self::assertSame('carlos@empresa.es', $row['user_email'], $actionType);
                self::assertSame([self::COM], $row['department_ids_snapshot'], $actionType);
            }
        }
    }

    /**
     * @param list<string> $fixtures
     */
    private function upload(string $departmentId, array $fixtures, ?string $clientName = null): void
    {
        $crawler = $this->client->request('GET', '/documents/upload');
        self::assertResponseIsSuccessful();
        $files = array_map(fn (string $fixture): UploadedFile => new UploadedFile($this->copy($fixture), $clientName ?? $fixture, null, null, true), $fixtures);

        $this->client->request(
            'POST',
            '/documents/upload',
            ['document_upload' => ['departmentId' => $departmentId, '_token' => $crawler->filter('input[name="document_upload[_token]"]')->attr('value')]],
            ['document_upload' => ['files' => $files]],
        );
    }

    private function reprocess(string $documentId): void
    {
        $crawler = $this->client->request('GET', '/documents/'.$documentId);
        $token = $crawler->filter('form[action$="/reprocess"] input[name="_token"]')->attr('value');
        $this->client->request('POST', '/documents/'.$documentId.'/reprocess', ['_token' => $token]);
        self::assertResponseRedirects('/documents/'.$documentId, 303);
        self::assertSame('pending', $this->documentStatus($documentId));
    }

    /**
     * La subida graba el mensaje en la cola de pruebas; aquí se envía por el
     * adaptador real a async_ingestion y lo consume messenger:consume, con
     * la respuesta de Docling del formato del documento.
     */
    private function consume(): void
    {
        $messages = $this->queue()->messages;
        self::assertArrayHasKey($this->forwarded, $messages, 'No hay ningún mensaje nuevo en cola.');
        $message = $messages[$this->forwarded++];
        $format = (string) $this->connection()->fetchOne('SELECT format FROM documents WHERE id = ?', [$message->documentId]);
        // Tras una petición HTTP, el siguiente Kernel::boot() reinicia los
        // servicios (services_resetter). messenger:consume arranca el kernel
        // y vaciaría el transporte en memoria: se adelanta ese reinicio.
        $kernel = self::$kernel ?? throw new \LogicException('Kernel sin arrancar.');
        $kernel->boot();
        $bus = self::getContainer()->get('ingestion.bus');
        \assert($bus instanceof MessageBusInterface);
        (new MessengerDocumentProcessingQueue($bus))->enqueue($message);
        $this->extractor()->returns(DoclingFixture::extracted(self::DOCLING[$format]));

        $tester = new CommandTester((new Application($kernel))->find('messenger:consume'));
        $tester->execute([
            'receivers' => ['async_ingestion'],
            '--bus' => 'ingestion.bus',
            '--limit' => '1',
            '--time-limit' => '10',
            '--no-reset' => null,
        ]);
        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertSame(0, $this->transport()->getMessageCount(), $tester->getDisplay());
    }

    private function pendingMessages(): int
    {
        return \count($this->queue()->messages) - $this->forwarded;
    }

    /**
     * @return array<string, string> nombre de archivo => id, por orden de subida
     */
    private function documentIds(string $departmentId): array
    {
        /** @var array<string, string> */
        return $this->connection()->fetchAllKeyValue(
            "SELECT original_filename, id FROM documents WHERE department_id = ? AND status <> 'deleted' ORDER BY uploaded_at, original_filename",
            [$departmentId],
        );
    }

    /**
     * @return list<?string>
     */
    private function rowStatuses(Crawler $crawler): array
    {
        return $crawler->filter('[data-test=document-row]')->each(static fn (Crawler $row): ?string => $row->attr('data-status'));
    }

    private function documentStatus(string $documentId): string
    {
        return (string) $this->connection()->fetchOne('SELECT status FROM documents WHERE id = ?', [$documentId]);
    }

    /**
     * @param list<mixed> $params
     */
    private function number(string $sql, array $params = []): int
    {
        $value = $this->connection()->fetchOne($sql, $params);
        \assert(is_numeric($value));

        return (int) $value;
    }

    private function logInAs(string $email): void
    {
        $this->logIn($email, self::PASSWORD);
        self::assertResponseRedirects('/cuenta');
    }

    private function switchTo(string $email): void
    {
        // El enlace de la navegación lleva el token CSRF del logout.
        $this->client->request('GET', '/documents');
        $this->client->clickLink('Cerrar sesión');
        self::assertResponseRedirects();
        $this->logInAs($email);
    }

    private function copy(string $fixture): string
    {
        $path = $this->workDir.'/'.bin2hex(random_bytes(6));
        copy($this->fixturePath($fixture), $path);

        return $path;
    }

    private function fixturePath(string $fixture): string
    {
        return DoclingFixture::DIRECTORY.'/source/'.$fixture;
    }

    private function queue(): RecordingDocumentProcessingQueue
    {
        $queue = self::getContainer()->get(RecordingDocumentProcessingQueue::class);
        \assert($queue instanceof RecordingDocumentProcessingQueue);

        return $queue;
    }

    private function extractor(): FakeDocumentExtractor
    {
        $extractor = self::getContainer()->get(FakeDocumentExtractor::class);
        \assert($extractor instanceof FakeDocumentExtractor);

        return $extractor;
    }

    private function transport(): InMemoryTransport
    {
        $transport = self::getContainer()->get('messenger.transport.async_ingestion');
        \assert($transport instanceof InMemoryTransport);

        return $transport;
    }
}
