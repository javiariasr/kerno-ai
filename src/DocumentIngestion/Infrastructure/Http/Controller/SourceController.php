<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Infrastructure\Http\Controller;

use App\DocumentIngestion\Application\Query\Source\FolderMappingReadModel;
use App\DocumentIngestion\Application\Query\Source\FolderMappingView;
use App\DocumentIngestion\Application\Query\Source\SourceConnectionReadModel;
use App\DocumentIngestion\Application\Query\Source\SourceConnectionView;
use App\DocumentIngestion\Application\Source\AdoptMapping;
use App\DocumentIngestion\Application\Source\LinkFolder;
use App\DocumentIngestion\Application\Source\PauseMapping;
use App\DocumentIngestion\Application\Source\RequestSourceSync;
use App\DocumentIngestion\Application\Source\ResumeMapping;
use App\DocumentIngestion\Application\Source\SecretRedactor;
use App\DocumentIngestion\Application\Source\UnlinkFolder;
use App\DocumentIngestion\Domain\Source\ConnectionStatus;
use App\DocumentIngestion\Domain\Source\Exception\FolderAlreadyLinked;
use App\DocumentIngestion\Domain\Source\Exception\FolderMappingNotFound;
use App\DocumentIngestion\Domain\Source\Exception\InactiveSourceConnection;
use App\DocumentIngestion\Domain\Source\Exception\InvalidRemoteReference;
use App\DocumentIngestion\Domain\Source\Exception\InvalidSourceTransition;
use App\DocumentIngestion\Domain\Source\Exception\RemoteAccessDenied;
use App\DocumentIngestion\Domain\Source\Exception\RemoteSourceUnavailable;
use App\DocumentIngestion\Domain\Source\Exception\SourceConnectionNotFound;
use App\DocumentIngestion\Domain\Source\Exception\SyncAlreadyInProgress;
use App\DocumentIngestion\Domain\Source\SyncTrigger;
use App\DocumentIngestion\Infrastructure\GoogleDrive\GoogleDriveFolderReference;
use App\DocumentIngestion\Infrastructure\Ui\UserDepartments;
use App\IdentityAccess\Application\Security\SecurityContext;
use App\Shared\Application\Bus\Command;
use App\Shared\Application\Bus\CommandBus;
use App\Shared\Application\Id\IdGenerator;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Carpetas de Drive vinculadas a los departamentos del responsable (D25).
 * Una vinculación de otro departamento responde 404, también a ROLE_ADMIN
 * (D10): el read model y los casos de uso solo ven las del SecurityContext.
 */
#[IsGranted('ROLE_MANAGER')]
#[Route('/documents/sources')]
final class SourceController extends AbstractController
{
    public const array ACTIONS = ['sync', 'pause', 'resume', 'adopt', 'unlink'];

    public function __construct(
        private readonly CommandBus $commands,
        private readonly FolderMappingReadModel $mappings,
        private readonly SourceConnectionReadModel $connections,
        private readonly UserDepartments $departments,
        private readonly IdGenerator $ids,
    ) {
    }

    #[Route('', name: 'source_index', methods: ['GET'])]
    public function index(SecurityContext $actor): Response
    {
        return $this->page($actor);
    }

    #[Route('/link', name: 'source_link', methods: ['POST'])]
    public function link(Request $request, SecurityContext $actor): Response
    {
        $input = [
            'department_id' => $request->request->getString('department_id'),
            'connection_id' => $request->request->getString('connection_id'),
            'folder' => trim($request->request->getString('folder')),
        ];
        if (!$this->isCsrfTokenValid('source-link', $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Token CSRF no válido.');
        }
        // El selector ya limita las opciones; el valor llega del navegador.
        $this->denyAccessUnlessGranted('DEPARTMENT_ACCESS', $input['department_id']);

        $connections = $this->activeConnections();
        $connectionId = 1 === \count($connections) ? $connections[0]->id : $input['connection_id'];

        try {
            $folderId = GoogleDriveFolderReference::folderId($input['folder']);
        } catch (InvalidRemoteReference) {
            return $this->page($actor, 'Pega la URL de la carpeta tal como aparece en Drive (https://drive.google.com/drive/folders/…) o solo su ID.', $input);
        }

        $mappingId = $this->ids->next();
        try {
            $this->commands->dispatch(new LinkFolder($actor, $mappingId, $connectionId, $input['department_id'], $folderId));
        } catch (RemoteAccessDenied $e) {
            $principal = $this->principalOf($connectionId);

            return $this->page($actor, \sprintf(
                'La cuenta de servicio no puede abrir esa carpeta. Compártela en Drive con %s (permiso de lector) y vuelve a intentarlo. Detalle: %s',
                $principal ?? 'la cuenta de servicio',
                SecretRedactor::redact($e->getMessage()),
            ), $input);
        } catch (FolderAlreadyLinked) {
            return $this->page($actor, 'Esa carpeta ya está vinculada a este departamento.', $input);
        } catch (SourceConnectionNotFound|InactiveSourceConnection) {
            return $this->page($actor, 'La conexión con Google Drive no está disponible: pide al administrador que la revise.', $input);
        } catch (RemoteSourceUnavailable $e) {
            return $this->page($actor, 'Google Drive no responde ahora mismo: '.SecretRedactor::redact($e->getMessage()), $input);
        }

        $mapping = $this->mappings->byId($actor, $mappingId);
        $this->commands->dispatch(new RequestSourceSync($mappingId, $this->ids->next(), SyncTrigger::Manual->value, $actor));
        $this->addFlash('success', \sprintf(
            'Carpeta «%s»%s vinculada. La primera sincronización está en cola.',
            $mapping->remoteFolderName ?? $folderId,
            null !== $mapping?->remoteDriveId ? ' (unidad compartida)' : '',
        ));

        return $this->redirectToRoute('source_index', status: Response::HTTP_SEE_OTHER);
    }

    #[Route('/{id}/{action}', name: 'source_action', requirements: ['id' => Requirement::UUID, 'action' => 'sync|pause|resume|adopt|unlink'], methods: ['POST'])]
    public function act(Request $request, SecurityContext $actor, string $id, string $action): Response
    {
        $mapping = $this->mappings->byId($actor, $id) ?? throw $this->createNotFoundException('Vinculación no encontrada.');
        if (!$this->isCsrfTokenValid(\sprintf('source-%s-%s', $action, $mapping->id), $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Token CSRF no válido.');
        }

        try {
            $message = match ($action) {
                'sync' => $this->sync($actor, $mapping),
                'pause' => $this->send(new PauseMapping($actor, $mapping->id), 'Vinculación en pausa: no se sincroniza hasta reanudarla. Los documentos se conservan.'),
                'resume' => $this->send(new ResumeMapping($actor, $mapping->id), 'Vinculación reanudada.'),
                'adopt' => $this->send(new AdoptMapping($actor, $mapping->id), 'Ahora eres el propietario de la vinculación: las sincronizaciones se hacen en tu nombre.'),
                default => $this->send(new UnlinkFolder($actor, $mapping->id), \sprintf('Carpeta «%s» desvinculada. Sus documentos importados se han borrado.', $mapping->remoteFolderName)),
            };
            $this->addFlash('success', $message);
        } catch (FolderMappingNotFound $e) {
            throw $this->createNotFoundException('Vinculación no encontrada.', $e);
        } catch (InvalidSourceTransition) {
            $this->addFlash('error', 'La vinculación no admite esa acción en su estado actual.');
        } catch (SyncAlreadyInProgress) {
            $this->addFlash('error', 'Ya hay una sincronización en curso para esta carpeta.');
        } catch (SourceConnectionNotFound|InactiveSourceConnection) {
            $this->addFlash('error', 'La conexión con Google Drive no está disponible: pide al administrador que la revise.');
        }

        return $this->redirectToRoute('source_index', status: Response::HTTP_SEE_OTHER);
    }

    private function sync(SecurityContext $actor, FolderMappingView $mapping): string
    {
        return $this->send(
            new RequestSourceSync($mapping->id, $this->ids->next(), SyncTrigger::Manual->value, $actor),
            \sprintf('Sincronización de «%s» en cola.', $mapping->remoteFolderName),
        );
    }

    private function send(Command $command, string $message): string
    {
        $this->commands->dispatch($command);

        return $message;
    }

    /**
     * @return list<SourceConnectionView>
     */
    private function activeConnections(): array
    {
        return array_values(array_filter($this->connections->list(), static fn (SourceConnectionView $c): bool => ConnectionStatus::Active === $c->status));
    }

    private function principalOf(string $connectionId): ?string
    {
        return $this->connections->byId($connectionId)?->principalEmail;
    }

    /**
     * @param array{department_id: string, connection_id: string, folder: string} $input
     */
    private function page(SecurityContext $actor, ?string $error = null, array $input = ['department_id' => '', 'connection_id' => '', 'folder' => '']): Response
    {
        if (!$actor->hasAuthorizedDepartments()) {
            throw $this->createAccessDeniedException('No perteneces a ningún departamento.');
        }
        $departments = $this->departments->choices($actor);
        if ('' === $input['department_id'] && 1 === \count($departments)) {
            $input['department_id'] = (string) reset($departments);
        }

        return $this->render('@DocumentIngestion/source/index.html.twig', [
            'connections' => $this->activeConnections(),
            'departments' => $departments,
            'input' => $input,
            'error' => $error,
        ], new Response(status: null === $error ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY));
    }
}
