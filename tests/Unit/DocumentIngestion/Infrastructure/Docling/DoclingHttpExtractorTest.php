<?php

declare(strict_types=1);

namespace App\Tests\Unit\DocumentIngestion\Infrastructure\Docling;

use App\DocumentIngestion\Domain\Document\DocumentFormat;
use App\DocumentIngestion\Domain\Document\DocumentId;
use App\DocumentIngestion\Domain\Document\FailureReason;
use App\DocumentIngestion\Domain\Document\FileName;
use App\DocumentIngestion\Domain\Document\OwningDepartmentId;
use App\DocumentIngestion\Domain\Extraction\Exception\ExtractionFailed;
use App\DocumentIngestion\Domain\Extraction\Exception\ExtractorUnavailable;
use App\DocumentIngestion\Domain\Storage\StorageKey;
use App\DocumentIngestion\Infrastructure\Docling\DoclingDocumentMapper;
use App\DocumentIngestion\Infrastructure\Docling\DoclingHttpExtractor;
use App\Tests\Support\DocumentIngestion\DoclingFixture;
use App\Tests\Support\DocumentIngestion\InMemoryDocumentStorage;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\ResponseInterface;

final class DoclingHttpExtractorTest extends TestCase
{
    private const string BASE_URI = 'http://docling:5001/';
    private const string TASK_ID = '3ff7fc62-cfed-45dd-8136-366a79ae6c79';
    private const int CONVERSION_TIMEOUT = 900;

    private InMemoryDocumentStorage $storage;
    private MockClock $clock;
    private StorageKey $original;

    /** @var list<array{method: string, url: string, body: string}> */
    private array $requests = [];

    protected function setUp(): void
    {
        $this->storage = new InMemoryDocumentStorage();
        $this->clock = new MockClock('2026-12-11 10:00:00');
        $this->original = StorageKey::forOriginal(
            new OwningDepartmentId('0193a5b0-0000-7000-8000-000000000001'),
            new DocumentId('0193a5b0-0000-7000-8000-0000000000d1'),
            DocumentFormat::Docx,
        );
        $this->storage->put($this->original, 'contenido-del-docx');
    }

    public function testSubmitsTheFilePollsUntilDoneAndMapsTheResult(): void
    {
        $taskId = json_decode(DoclingFixture::response('docx', 'submit'), true, flags: \JSON_THROW_ON_ERROR)['task_id'];
        self::assertIsString($taskId);
        $extractor = $this->extractor([
            self::json(DoclingFixture::response('docx', 'submit')),
            self::json('{"task_id":"'.$taskId.'","task_status":"started"}'),
            self::json(DoclingFixture::response('docx', 'status')),
            self::json(DoclingFixture::response('docx', 'result')),
        ]);

        $document = $extractor->extract($this->original, DocumentFormat::Docx, new FileName('procedimiento.docx'));

        self::assertEquals(DoclingFixture::extracted('docx'), $document);

        self::assertSame(
            [
                'POST '.self::BASE_URI.'v1/convert/file/async',
                'GET '.self::BASE_URI.'v1/status/poll/'.$taskId.'?wait=5',
                'GET '.self::BASE_URI.'v1/status/poll/'.$taskId.'?wait=5',
                'GET '.self::BASE_URI.'v1/result/'.$taskId,
            ],
            array_map(static fn (array $request): string => $request['method'].' '.$request['url'], $this->requests),
        );
        // Una pausa entre las dos consultas de estado.
        self::assertEquals(new \DateTimeImmutable('2026-12-11 10:00:02'), $this->clock->now());
    }

    public function testMultipartCarriesTheFileAndTheConversionOptions(): void
    {
        $this->extractor([
            self::json(DoclingFixture::response('docx', 'submit')),
            self::json(DoclingFixture::response('docx', 'status')),
            self::json(DoclingFixture::response('docx', 'result')),
        ])->extract($this->original, DocumentFormat::Docx, new FileName('Procedimiento de alta.docx'));

        $body = $this->requests[0]['body'];
        self::assertMatchesRegularExpression(
            '~Content-Type: application/vnd\.openxmlformats-officedocument\.wordprocessingml\.document\r\n(?:[^\r\n]+\r\n)*'
            .'Content-Disposition: form-data; name="files"; filename="document\.docx"\r\n\r\ncontenido-del-docx\r\n~',
            $body,
        );
        // El nombre original no sale del servidor.
        self::assertStringNotContainsString('Procedimiento de alta', $body);

        foreach ([
            'from_formats' => 'docx',
            'to_formats' => 'json',
            'do_ocr' => 'true',
            'force_ocr' => 'false',
            'do_pdf_heading_hierarchy' => 'true',
            'include_images' => 'false',
            'document_timeout' => (string) self::CONVERSION_TIMEOUT,
        ] as $field => $value) {
            self::assertMatchesRegularExpression(
                \sprintf('~name="%s"\r\n\r\n%s\r\n~', preg_quote($field, '~'), preg_quote($value, '~')),
                $body,
                $field,
            );
        }
    }

    public function testPartialSuccessIsAccepted(): void
    {
        $document = $this->extractor([
            self::json(DoclingFixture::response('pdf-texto', 'submit')),
            self::json('{"task_id":"'.self::TASK_ID.'","task_status":"partial_success"}'),
            self::json(DoclingFixture::response('pdf-texto', 'result')),
        ])->extract($this->original, DocumentFormat::Pdf, new FileName('propuesta.pdf'));

        self::assertSame(2, $document->pageCount);
    }

    public function testServiceErrorIsTransient(): void
    {
        $error = $this->extractionError([new MockResponse('{"detail":"overloaded"}', ['http_code' => 503])]);

        self::assertInstanceOf(ExtractorUnavailable::class, $error);
        self::assertSame(FailureReason::ServiceUnavailable, $error->reason);
        self::assertStringContainsString('HTTP 503', $error->getMessage());
    }

    public function testConnectionErrorIsTransient(): void
    {
        $error = $this->extractionError([new MockResponse('', ['error' => 'Failed to connect to docling port 5001: Connection refused'])]);

        self::assertInstanceOf(ExtractorUnavailable::class, $error);
        self::assertStringContainsString('Connection refused', $error->getMessage());
    }

    public function testRequestIdleTimeoutIsTransient(): void
    {
        // Un trozo vacío en el cuerpo de MockResponse simula un timeout.
        $error = $this->extractionError([new MockResponse([''])]);

        self::assertInstanceOf(ExtractorUnavailable::class, $error);
    }

    public function testLostTaskIsTransient(): void
    {
        $error = $this->extractionError([
            self::json(DoclingFixture::response('docx', 'submit')),
            new MockResponse('{"detail":"Task not found."}', ['http_code' => 404]),
        ]);

        self::assertInstanceOf(ExtractorUnavailable::class, $error);
    }

    public function testConversionThatExceedsTheDeadlineTimesOut(): void
    {
        $pending = static fn (): MockResponse => self::json('{"task_id":"'.self::TASK_ID.'","task_status":"started"}');
        $responses = [self::json(DoclingFixture::response('docx', 'submit'))];
        // 900 s / 2 s entre consultas: 451 consultas hasta pasar del plazo.
        for ($i = 0; $i < 451; ++$i) {
            $responses[] = $pending();
        }

        $error = $this->extractionError($responses);

        self::assertInstanceOf(ExtractorUnavailable::class, $error);
        self::assertSame(FailureReason::Timeout, $error->reason);
        self::assertEquals(new \DateTimeImmutable('2026-12-11 10:15:00'), $this->clock->now());
        self::assertCount(452, $this->requests);
    }

    public function testRejectedFileIsPermanent(): void
    {
        $error = $this->extractionError([
            new MockResponse('{"detail":[{"msg":"Input should be a valid list","loc":["body","files"]}]}', ['http_code' => 422]),
        ]);

        self::assertInstanceOf(ExtractionFailed::class, $error);
        self::assertSame(FailureReason::ExtractionFailed, $error->reason);
        self::assertStringContainsString('HTTP 422', $error->getMessage());
        self::assertStringContainsString('Input should be a valid list', $error->getMessage());
    }

    public function testFailedTaskIsPermanent(): void
    {
        $error = $this->extractionError([
            self::json(DoclingFixture::response('docx', 'submit')),
            self::json('{"task_id":"'.self::TASK_ID.'","task_status":"failure","error_message":"File format not allowed"}'),
        ]);

        self::assertInstanceOf(ExtractionFailed::class, $error);
        self::assertStringContainsString('File format not allowed', $error->getMessage());
    }

    public function testResultWithoutJsonContentIsPermanent(): void
    {
        $error = $this->extractionError([
            self::json(DoclingFixture::response('docx', 'submit')),
            self::json(DoclingFixture::response('docx', 'status')),
            self::json('{"document":{"filename":"document.docx","json_content":null},"status":"success","errors":[]}'),
        ]);

        self::assertInstanceOf(ExtractionFailed::class, $error);
        self::assertStringContainsString('json_content', $error->getMessage());
    }

    public function testDocumentWithoutTextIsEmptyContent(): void
    {
        $empty = ['body' => ['children' => []], 'groups' => [], 'texts' => [], 'tables' => [], 'pages' => ['1' => []]];
        $error = $this->extractionError([
            self::json(DoclingFixture::response('docx', 'submit')),
            self::json(DoclingFixture::response('docx', 'status')),
            self::json((string) json_encode(['document' => ['json_content' => $empty], 'status' => 'success', 'errors' => []])),
        ]);

        self::assertInstanceOf(ExtractionFailed::class, $error);
        self::assertSame(FailureReason::EmptyContent, $error->reason);
    }

    public function testMissingOriginalIsPermanent(): void
    {
        $this->storage->deleteDocument($this->original->departmentId(), $this->original->documentId());

        $error = $this->extractionError([]);

        self::assertInstanceOf(ExtractionFailed::class, $error);
        self::assertSame([], $this->requests);
    }

    /**
     * @param list<MockResponse> $responses
     */
    private function extractor(array $responses): DoclingHttpExtractor
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options) use (&$responses): ResponseInterface {
            $this->requests[] = ['method' => $method, 'url' => $url, 'body' => self::bodyOf($options)];
            $response = array_shift($responses);
            self::assertNotNull($response, \sprintf('Petición no esperada: %s %s', $method, $url));

            return $response;
        }, self::BASE_URI);

        return new DoclingHttpExtractor($client, $this->storage, new DoclingDocumentMapper(), $this->clock, self::CONVERSION_TIMEOUT);
    }

    /**
     * @param list<MockResponse> $responses
     */
    private function extractionError(array $responses): ExtractionFailed|ExtractorUnavailable
    {
        try {
            $this->extractor($responses)->extract($this->original, DocumentFormat::Docx, new FileName('procedimiento.docx'));
        } catch (ExtractionFailed|ExtractorUnavailable $e) {
            return $e;
        }

        self::fail('Se esperaba un error de extracción.');
    }

    private static function json(string $body): MockResponse
    {
        return new MockResponse($body, ['response_headers' => ['content-type' => 'application/json']]);
    }

    /**
     * @param array<string, mixed> $options
     */
    private static function bodyOf(array $options): string
    {
        $body = $options['body'] ?? '';
        if ($body instanceof \Closure) {
            $contents = '';
            while ('' !== ($chunk = $body(16384))) {
                \assert(\is_string($chunk));
                $contents .= $chunk;
            }

            return $contents;
        }

        return \is_string($body) ? $body : '';
    }
}
