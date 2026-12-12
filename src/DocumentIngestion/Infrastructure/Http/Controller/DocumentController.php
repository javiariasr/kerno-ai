<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Infrastructure\Http\Controller;

use App\DocumentIngestion\Application\Command\DeleteDocument;
use App\DocumentIngestion\Application\Command\ReprocessDocument;
use App\DocumentIngestion\Application\Command\UploadDocument;
use App\DocumentIngestion\Application\Query\DocumentView;
use App\DocumentIngestion\Application\Query\GetDocument;
use App\DocumentIngestion\Domain\Document\DocumentFormat;
use App\DocumentIngestion\Domain\Document\DocumentId;
use App\DocumentIngestion\Domain\Document\Exception\DocumentManagedAtSource;
use App\DocumentIngestion\Domain\Document\Exception\DocumentNotFound;
use App\DocumentIngestion\Domain\Document\Exception\DuplicateDocument;
use App\DocumentIngestion\Domain\Document\Exception\InvalidDocumentSize;
use App\DocumentIngestion\Domain\Document\Exception\InvalidFileName;
use App\DocumentIngestion\Domain\Document\Exception\InvalidStatusTransition;
use App\DocumentIngestion\Domain\Document\Exception\UnsupportedDocumentFormat;
use App\DocumentIngestion\Domain\Document\OwningDepartmentId;
use App\DocumentIngestion\Domain\Storage\DocumentStorage;
use App\DocumentIngestion\Domain\Storage\Exception\StoredFileNotFound;
use App\DocumentIngestion\Domain\Storage\StorageKey;
use App\DocumentIngestion\Infrastructure\Ui\Form\DocumentUploadType;
use App\DocumentIngestion\Infrastructure\Ui\Form\Model\DocumentUploadFormModel;
use App\DocumentIngestion\Infrastructure\Ui\Component\DocumentTable;
use App\DocumentIngestion\Infrastructure\Ui\UserDepartments;
use App\IdentityAccess\Application\Security\SecurityContext;
use App\Shared\Application\Bus\CommandBus;
use App\Shared\Application\Bus\QueryBus;
use App\Shared\Application\Id\IdGenerator;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;

/**
 * Documentos de los departamentos del usuario. Un documento de otro
 * departamento responde 404 para cualquier rol, ROLE_ADMIN incluido (D10):
 * GetDocument solo encuentra documentos de los departamentos del
 * SecurityContext.
 */
#[Route('/documents')]
final class DocumentController extends AbstractController
{
    public function __construct(
        private readonly CommandBus $commands,
        private readonly QueryBus $queries,
        private readonly IdGenerator $ids,
        private readonly UserDepartments $departments,
        private readonly DocumentStorage $storage,
    ) {
    }

    #[Route('', name: 'document_index', methods: ['GET'])]
    public function index(SecurityContext $actor): Response
    {
        return $this->render('@DocumentIngestion/document/index.html.twig', [
            'can_upload' => self::canUpload($actor),
        ]);
    }

    #[Route('/upload', name: 'document_upload', methods: ['GET', 'POST'])]
    public function upload(Request $request, SecurityContext $actor): Response
    {
        $this->denyAccessUnlessGranted('ROLE_MANAGER');
        if (!$actor->hasAuthorizedDepartments()) {
            throw $this->createAccessDeniedException('No perteneces a ningún departamento.');
        }

        $model = new DocumentUploadFormModel();
        $choices = $this->departments->choices($actor);
        if (1 === \count($choices)) {
            $model->departmentId = reset($choices);
        }
        $form = $this->createForm(DocumentUploadType::class, $model, ['departments' => $choices]);
        $form->handleRequest($request);

        if (!$form->isSubmitted() || !$form->isValid()) {
            return $this->render('@DocumentIngestion/document/upload.html.twig', ['form' => $form]);
        }

        $departmentId = (string) $model->departmentId;
        // El selector ya limita las opciones; se comprueba igualmente porque
        // el valor llega del navegador.
        $this->denyAccessUnlessGranted('DEPARTMENT_ACCESS', $departmentId);

        $uploaded = 0;
        $detector = new \finfo(\FILEINFO_MIME_TYPE);
        foreach ($model->files as $file) {
            $name = $file->getClientOriginalName();
            // El tipo que declara el navegador no cuenta: se detecta por el contenido.
            $mimeType = $detector->file($file->getPathname()) ?: 'application/octet-stream';
            $id = $this->ids->next();

            try {
                $this->commands->dispatch(new UploadDocument($actor, $id, $departmentId, $file->getPathname(), $name, $mimeType));
                ++$uploaded;
            } catch (DuplicateDocument $e) {
                $this->addFlash('duplicate', ['file_name' => $name, 'existing_id' => $e->existingId->value]);
            } catch (UnsupportedDocumentFormat) {
                $form->get('files')->addError(new FormError(\sprintf('%s: el contenido no es PDF, DOCX, XLSX ni PPTX (tipo detectado: %s).', $name, $mimeType)));
            } catch (InvalidDocumentSize|InvalidFileName $e) {
                $form->get('files')->addError(new FormError(\sprintf('%s: %s', $name, $e->getMessage())));
            }
        }

        if ($uploaded > 0) {
            $this->addFlash('success', 1 === $uploaded ? 'Documento subido. Se procesará en unos momentos.' : \sprintf('%d documentos subidos. Se procesarán en unos momentos.', $uploaded));
        }
        if (\count($form->getErrors(true)) > 0) {
            return $this->render('@DocumentIngestion/document/upload.html.twig', ['form' => $form], new Response(status: Response::HTTP_UNPROCESSABLE_ENTITY));
        }

        return $this->redirectToRoute('document_index', status: Response::HTTP_SEE_OTHER);
    }

    #[Route('/{id}', name: 'document_show', requirements: ['id' => Requirement::UUID], methods: ['GET'])]
    public function show(Request $request, SecurityContext $actor, string $id): Response
    {
        $document = $this->document($actor, $id);

        return $this->render('@DocumentIngestion/document/show.html.twig', [
            'document' => $document,
            'list_params' => self::listParams($request),
            'can_manage' => $this->isGranted('ROLE_MANAGER') && $this->isGranted('DEPARTMENT_ACCESS', $document->departmentId),
        ]);
    }

    #[Route('/{id}/download', name: 'document_download', requirements: ['id' => Requirement::UUID], methods: ['GET'])]
    public function download(SecurityContext $actor, string $id): Response
    {
        $document = $this->document($actor, $id);
        if (!$this->isGranted('DEPARTMENT_ACCESS', $document->departmentId)) {
            throw $this->createNotFoundException('Documento no encontrado.');
        }

        $format = DocumentFormat::from($document->format);
        $key = StorageKey::forOriginal(new OwningDepartmentId($document->departmentId), new DocumentId($document->id), $format);
        try {
            $stream = $this->storage->open($key);
        } catch (StoredFileNotFound $e) {
            throw $this->createNotFoundException('El archivo original no está disponible.', $e);
        }

        // El almacenamiento entrega un flujo y no una ruta: StreamedResponse
        // lo envía por bloques sin cargarlo en memoria.
        $response = new StreamedResponse(static function () use ($stream): void {
            try {
                while (!feof($stream)) {
                    echo fread($stream, 1024 * 1024);
                    flush();
                }
            } finally {
                fclose($stream);
            }
        });
        $response->headers->set('Content-Type', $format->mimeType());
        $response->headers->set('Content-Length', (string) $document->sizeBytes);
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Content-Disposition', HeaderUtils::makeDisposition(
            HeaderUtils::DISPOSITION_ATTACHMENT,
            $document->fileName,
            self::asciiFallback($document->fileName, $format),
        ));

        return $response;
    }

    #[Route('/{id}/reprocess', name: 'document_reprocess', requirements: ['id' => Requirement::UUID], methods: ['POST'])]
    public function reprocess(Request $request, SecurityContext $actor, string $id): Response
    {
        $document = $this->manageableDocument($request, $actor, $id, 'reprocess');

        try {
            $this->commands->dispatch(new ReprocessDocument($actor, $document->id));
            $this->addFlash('success', \sprintf('%s se volverá a procesar.', $document->fileName));
        } catch (InvalidStatusTransition) {
            $this->addFlash('error', 'El documento se está procesando: espera a que termine para reprocesarlo.');
        }

        return $this->redirectToRoute('document_show', ['id' => $document->id, ...self::listParams($request)], Response::HTTP_SEE_OTHER);
    }

    #[Route('/{id}/delete', name: 'document_delete', requirements: ['id' => Requirement::UUID], methods: ['POST'])]
    public function delete(Request $request, SecurityContext $actor, string $id): Response
    {
        $document = $this->manageableDocument($request, $actor, $id, 'delete');

        try {
            $this->commands->dispatch(new DeleteDocument($actor, $document->id));
        } catch (DocumentManagedAtSource) {
            $this->addFlash('error', \sprintf('%s se gestiona desde su carpeta vinculada: quítalo de la carpeta o desvincúlala.', $document->fileName));

            return $this->redirectToRoute('document_show', ['id' => $document->id, ...self::listParams($request)], Response::HTTP_SEE_OTHER);
        }
        $this->addFlash('success', \sprintf('%s se ha borrado.', $document->fileName));

        return $this->redirectToRoute('document_index', self::listParams($request), Response::HTTP_SEE_OTHER);
    }

    /**
     * Filtros y página del listado desde el que se abrió el documento, para
     * volver al mismo sitio.
     *
     * @return array<string, string>
     */
    private static function listParams(Request $request): array
    {
        return array_filter(
            array_intersect_key($request->query->all(), array_flip(DocumentTable::URL_PARAMS)),
            \is_string(...),
        );
    }

    public static function canUpload(SecurityContext $actor): bool
    {
        return $actor->hasRole('ROLE_MANAGER') && $actor->hasAuthorizedDepartments();
    }

    /**
     * Orden de las comprobaciones: un documento ajeno es 404 para todos; uno
     * propio sin ROLE_MANAGER, 403.
     */
    private function manageableDocument(Request $request, SecurityContext $actor, string $id, string $action): DocumentView
    {
        $document = $this->document($actor, $id);
        $this->denyAccessUnlessGranted('ROLE_MANAGER');
        $this->denyAccessUnlessGranted('DEPARTMENT_ACCESS', $document->departmentId);

        if (!$this->isCsrfTokenValid(\sprintf('document-%s-%s', $action, $document->id), (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Token CSRF no válido.');
        }

        return $document;
    }

    private function document(SecurityContext $actor, string $id): DocumentView
    {
        try {
            return $this->queries->ask(new GetDocument($actor, $id));
        } catch (DocumentNotFound $e) {
            throw $this->createNotFoundException('Documento no encontrado.', $e);
        }
    }

    private static function asciiFallback(string $fileName, DocumentFormat $format): string
    {
        $base = preg_replace('/[^A-Za-z0-9._-]+/', '_', pathinfo($fileName, \PATHINFO_FILENAME)) ?? '';
        $base = trim($base, '_');

        return ('' === $base ? 'documento' : $base).'.'.$format->extension();
    }
}
