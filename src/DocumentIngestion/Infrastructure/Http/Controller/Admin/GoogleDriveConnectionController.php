<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Infrastructure\Http\Controller\Admin;

use App\DocumentIngestion\Application\Query\Source\SourceConnectionReadModel;
use App\DocumentIngestion\Application\Query\Source\SourceConnectionView;
use App\DocumentIngestion\Application\Source\RegisterSourceConnection;
use App\DocumentIngestion\Application\Source\SecretRedactor;
use App\DocumentIngestion\Application\Source\VerifySourceConnection;
use App\DocumentIngestion\Domain\Source\CredentialCipher;
use App\DocumentIngestion\Domain\Source\Exception\InvalidSourceConnection;
use App\DocumentIngestion\Domain\Source\Exception\RemoteAccessDenied;
use App\DocumentIngestion\Domain\Source\Exception\RemoteSourceUnavailable;
use App\DocumentIngestion\Domain\Source\Exception\SourceConnectionAlreadyExists;
use App\DocumentIngestion\Domain\Source\Exception\SourceConnectionNotFound;
use App\DocumentIngestion\Domain\Source\SourceProvider;
use App\DocumentIngestion\Infrastructure\GoogleDrive\GoogleServiceAccountKey;
use App\DocumentIngestion\Infrastructure\GoogleDrive\InvalidServiceAccountKey;
use App\IdentityAccess\Application\Security\SecurityContext;
use App\Shared\Application\Bus\CommandBus;
use App\Shared\Application\Id\IdGenerator;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Conexión de Google Drive con una cuenta de servicio (D14, D25).
 *
 * El JSON de la clave solo existe dentro de esta petición: se valida, se
 * cifra aquí mismo y se borra de memoria. Al bus llegan las credenciales
 * cifradas y el email de la cuenta. Para que tampoco llegue al profiler:
 * - no se usa el componente Form (su collector guarda lo enviado);
 * - el formulario es multipart, así que el cuerpo no queda en
 *   Request::getContent() (que el profiler también guarda);
 * - el campo pegado se quita de $request->request nada más leerlo, antes de
 *   que el profiler recoja la petición al final.
 */
#[IsGranted('ROLE_ADMIN')]
#[Route('/admin/integrations/google-drive')]
final class GoogleDriveConnectionController extends AbstractController
{
    public const string FILE_FIELD = 'credentials_file';
    public const string PASTE_FIELD = 'credentials_json';
    private const int MAX_KEY_BYTES = 64 * 1024;
    private const string CSRF_REGISTER = 'google-drive-connection';

    public function __construct(
        private readonly CommandBus $commands,
        private readonly SourceConnectionReadModel $connections,
        private readonly CredentialCipher $cipher,
        private readonly IdGenerator $ids,
    ) {
    }

    #[Route('', name: 'admin_integrations_google_drive', methods: ['GET'])]
    public function index(): Response
    {
        return $this->page();
    }

    #[Route('', name: 'admin_integrations_google_drive_register', methods: ['POST'])]
    public function register(Request $request, SecurityContext $actor): Response
    {
        $json = $this->takeKeyJson($request);
        if (!$this->isCsrfTokenValid(self::CSRF_REGISTER, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Token CSRF no válido.');
        }
        if (null === $json) {
            return $this->page('Sube el archivo JSON de la cuenta de servicio o pega su contenido.');
        }

        try {
            $key = GoogleServiceAccountKey::fromJson($json);
        } catch (InvalidServiceAccountKey $e) {
            return $this->page('La clave no es válida: '.$e->getMessage());
        } finally {
            sodium_memzero($json);
        }

        try {
            $encrypted = $this->cipher->encrypt($key->json());
            $principalEmail = $key->clientEmail();
        } finally {
            $key->wipe();
        }

        $name = trim($request->request->getString('name'));
        try {
            $this->commands->dispatch(new RegisterSourceConnection(
                $actor,
                $this->ids->next(),
                SourceProvider::GoogleDrive->value,
                '' === $name ? 'Google Drive' : $name,
                $encrypted->value,
                $principalEmail,
            ));
        } catch (RemoteAccessDenied|RemoteSourceUnavailable $e) {
            return $this->page('Google no aceptó la cuenta de servicio: '.SecretRedactor::redact($e->getMessage()));
        } catch (SourceConnectionAlreadyExists|InvalidSourceConnection $e) {
            return $this->page($e->getMessage());
        }

        $this->addFlash('success', \sprintf('Conexión guardada. Comparte las carpetas de Drive con %s y vincúlalas desde Carpetas vinculadas.', $principalEmail));

        return $this->redirectToRoute('admin_integrations_google_drive', status: Response::HTTP_SEE_OTHER);
    }

    #[Route('/{id}/verify', name: 'admin_integrations_google_drive_verify', requirements: ['id' => Requirement::UUID], methods: ['POST'])]
    public function verify(Request $request, SecurityContext $actor, string $id): Response
    {
        if (!$this->isCsrfTokenValid('google-drive-verify-'.$id, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Token CSRF no válido.');
        }

        try {
            $this->commands->dispatch(new VerifySourceConnection($actor, $id));
        } catch (SourceConnectionNotFound $e) {
            throw $this->createNotFoundException('Conexión no encontrada.', $e);
        } catch (RemoteSourceUnavailable $e) {
            $this->addFlash('error', 'No se pudo contactar con Google: '.SecretRedactor::redact($e->getMessage()));

            return $this->redirectToRoute('admin_integrations_google_drive', status: Response::HTTP_SEE_OTHER);
        }

        $connection = $this->connections->byId($id);
        if (null !== $connection && null === $connection->lastError) {
            $this->addFlash('success', \sprintf('%s responde correctamente.', $connection->name));
        } else {
            $this->addFlash('error', \sprintf('%s no supera la prueba: %s', $connection->name ?? 'La conexión', SecretRedactor::redact((string) $connection?->lastError)));
        }

        return $this->redirectToRoute('admin_integrations_google_drive', status: Response::HTTP_SEE_OTHER);
    }

    /**
     * Lee la clave del archivo subido o del texto pegado y quita el texto de
     * la petición en el mismo paso, pase lo que pase después.
     */
    private function takeKeyJson(Request $request): ?string
    {
        $pasted = $request->request->getString(self::PASTE_FIELD);
        $request->request->remove(self::PASTE_FIELD);
        if (!str_starts_with((string) $request->headers->get('Content-Type'), 'multipart/form-data')) {
            sodium_memzero($pasted);

            throw new BadRequestHttpException('El formulario de credenciales se envía como multipart/form-data.');
        }

        $file = $request->files->get(self::FILE_FIELD);
        if ($file instanceof UploadedFile && $file->isValid()) {
            sodium_memzero($pasted);
            if ($file->getSize() > self::MAX_KEY_BYTES) {
                return null;
            }
            $content = file_get_contents($file->getPathname());

            return false === $content || '' === trim($content) ? null : $content;
        }

        return '' === trim($pasted) ? null : $pasted;
    }

    private function page(?string $error = null): Response
    {
        return $this->render('@DocumentIngestion/admin/google_drive.html.twig', [
            'connections' => array_values(array_filter(
                $this->connections->list(),
                // Con más proveedores, match obliga a decidir aquí.
                static fn (SourceConnectionView $c): bool => match ($c->provider) {
                    SourceProvider::GoogleDrive => true,
                },
            )),
            'error' => $error,
        ], new Response(status: null === $error ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY));
    }
}
