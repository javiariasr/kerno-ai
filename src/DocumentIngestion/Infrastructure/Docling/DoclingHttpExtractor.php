<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Infrastructure\Docling;

use App\DocumentIngestion\Domain\Document\DocumentFormat;
use App\DocumentIngestion\Domain\Document\FileName;
use App\DocumentIngestion\Domain\Extraction\DocumentExtractor;
use App\DocumentIngestion\Domain\Extraction\Exception\ExtractionFailed;
use App\DocumentIngestion\Domain\Extraction\Exception\ExtractorUnavailable;
use App\DocumentIngestion\Domain\Extraction\ExtractedDocument;
use App\DocumentIngestion\Domain\Storage\DocumentStorage;
use App\DocumentIngestion\Domain\Storage\Exception\StoredFileNotFound;
use App\DocumentIngestion\Domain\Storage\StorageKey;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Mime\Part\DataPart;
use Symfony\Component\Mime\Part\Multipart\FormDataPart;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Extracción con la API asíncrona de docling-serve: envío del archivo,
 * consulta del estado hasta que termina y descarga del resultado. La API
 * síncrona mantendría abierta una petición durante todo el OCR.
 *
 * Errores: 5xx, 404, 408, 429, errores de red y el tiempo agotado son
 * transitorios (ExtractorUnavailable). Un 404 en el estado o el resultado
 * suele indicar que docling-serve se reinició y perdió la tarea; el
 * reintento la vuelve a enviar. El resto de 4xx, una tarea fallida o un
 * resultado sin contenido son permanentes (ExtractionFailed).
 */
final readonly class DoclingHttpExtractor implements DocumentExtractor
{
    private const int POLL_INTERVAL_SECONDS = 2;

    /** Segundos que docling-serve retiene la consulta si el estado no cambia. */
    private const int POLL_WAIT_SECONDS = 5;

    private const array TERMINAL_STATES = ['success', 'partial_success', 'failure'];

    public function __construct(
        #[Target('docling.client')]
        private HttpClientInterface $client,
        private DocumentStorage $storage,
        private DoclingDocumentMapper $mapper,
        private ClockInterface $clock,
        #[Autowire(env: 'int:DOCLING_CONVERSION_TIMEOUT')]
        private int $conversionTimeoutSeconds,
    ) {
    }

    public function extract(StorageKey $original, DocumentFormat $format, FileName $fileName): ExtractedDocument
    {
        $deadline = $this->clock->now()->modify(\sprintf('+%d seconds', $this->conversionTimeoutSeconds));

        $taskId = $this->submit($original, $format);
        $this->waitUntilFinished($taskId, $deadline);
        $result = $this->request('GET', '/v1/result/'.rawurlencode($taskId));

        if ('failure' === ($result['status'] ?? null)) {
            throw ExtractionFailed::rejected(self::errorsOf($result));
        }

        $content = \is_array($result['document'] ?? null) ? ($result['document']['json_content'] ?? null) : null;
        if (!\is_array($content)) {
            throw ExtractionFailed::rejected('la respuesta de Docling no incluye json_content');
        }

        try {
            $document = $this->mapper->map($content, $format);
        } catch (\UnexpectedValueException $e) {
            throw ExtractionFailed::rejected($e->getMessage(), $e);
        }

        if (!$document->hasContent()) {
            throw ExtractionFailed::emptyContent();
        }

        return $document;
    }

    private function submit(StorageKey $original, DocumentFormat $format): string
    {
        try {
            $stream = $this->storage->open($original);
        } catch (StoredFileNotFound $e) {
            throw ExtractionFailed::rejected('el archivo original no está en el almacenamiento', $e);
        }

        try {
            // El nombre real del archivo no sale del servidor: basta la extensión.
            $form = new FormDataPart([
                'files' => new DataPart($stream, 'document.'.$format->extension(), $format->mimeType()),
                'from_formats' => $format->value,
                'to_formats' => 'json',
                'do_ocr' => 'true',
                'force_ocr' => 'false',
                'do_pdf_heading_hierarchy' => 'true',
                // Las imágenes en base64 no aportan texto y multiplican el tamaño.
                'include_images' => 'false',
                'image_export_mode' => 'placeholder',
                'abort_on_error' => 'false',
                'document_timeout' => (string) $this->conversionTimeoutSeconds,
            ]);

            $response = $this->request('POST', '/v1/convert/file/async', [
                'headers' => $form->getPreparedHeaders()->toArray(),
                'body' => $form->bodyToIterable(),
            ]);
        } finally {
            if (\is_resource($stream)) {
                fclose($stream);
            }
        }

        $taskId = $response['task_id'] ?? null;
        if (!\is_string($taskId) || '' === $taskId) {
            throw ExtractorUnavailable::unreachable('Docling no devolvió el identificador de la tarea');
        }

        return $taskId;
    }

    private function waitUntilFinished(string $taskId, \DateTimeImmutable $deadline): void
    {
        while (true) {
            $status = $this->request('GET', '/v1/status/poll/'.rawurlencode($taskId), [
                'query' => ['wait' => self::POLL_WAIT_SECONDS],
            ]);
            $state = $status['task_status'] ?? null;

            if ('failure' === $state) {
                $message = $status['error_message'] ?? null;
                throw ExtractionFailed::rejected(\is_string($message) && '' !== $message ? $message : 'la conversión terminó con error');
            }
            if (\in_array($state, self::TERMINAL_STATES, true)) {
                return;
            }
            if ($this->clock->now() >= $deadline) {
                throw ExtractorUnavailable::timedOut($this->conversionTimeoutSeconds);
            }

            // wait= responde en cuanto cambia el estado (pending -> started),
            // no al terminar: sin esta pausa la consulta se repite sin parar.
            $this->clock->sleep(self::POLL_INTERVAL_SECONDS);
        }
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return array<mixed>
     */
    private function request(string $method, string $path, array $options = []): array
    {
        try {
            $response = $this->client->request($method, ltrim($path, '/'), $options);
            $status = $response->getStatusCode();

            if ($status >= 500 || \in_array($status, [404, 408, 429], true)) {
                throw ExtractorUnavailable::unreachable(\sprintf('HTTP %d en %s %s', $status, $method, $path));
            }
            if ($status >= 400) {
                throw ExtractionFailed::rejected(\sprintf('HTTP %d: %s', $status, self::detailOf($response->getContent(false))));
            }

            return $response->toArray();
        } catch (ExceptionInterface $e) {
            // Red, tiempo de espera de la petición o JSON ilegible.
            throw ExtractorUnavailable::unreachable($e->getMessage(), $e);
        }
    }

    private static function detailOf(string $body): string
    {
        $decoded = json_decode($body, true);
        $detail = \is_array($decoded) ? ($decoded['detail'] ?? null) : null;
        if (\is_string($detail)) {
            return $detail;
        }
        if (null !== $detail) {
            return (string) json_encode($detail, \JSON_UNESCAPED_UNICODE);
        }

        return '' === trim($body) ? 'sin detalle' : mb_substr(trim($body), 0, 300);
    }

    /**
     * @param array<mixed> $result
     */
    private static function errorsOf(array $result): string
    {
        $messages = [];
        foreach (\is_array($result['errors'] ?? null) ? $result['errors'] : [] as $error) {
            if (\is_array($error) && \is_string($error['error_message'] ?? null)) {
                $messages[] = $error['error_message'];
            }
        }

        return [] === $messages ? 'la conversión terminó con error' : implode('; ', $messages);
    }
}
