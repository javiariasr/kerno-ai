<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Infrastructure\Ui\Component;

use App\DocumentIngestion\Application\Query\DocumentListCriteria;
use App\DocumentIngestion\Application\Query\DocumentPage;
use App\DocumentIngestion\Application\Query\ListDocuments;
use App\DocumentIngestion\Domain\Document\DocumentStatus;
use App\DocumentIngestion\Infrastructure\Ui\DocumentLabels;
use App\DocumentIngestion\Infrastructure\Ui\PageWindow;
use App\DocumentIngestion\Infrastructure\Ui\UserDepartments;
use App\IdentityAccess\Application\Department\View\DepartmentView;
use App\IdentityAccess\Application\Security\SecurityContextProvider;
use App\Shared\Application\Bus\QueryBus;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveAction;
use Symfony\UX\LiveComponent\Attribute\LiveArg;
use Symfony\UX\LiveComponent\Attribute\LiveProp;
use Symfony\UX\LiveComponent\Attribute\PreDehydrate;
use Symfony\UX\LiveComponent\DefaultActionTrait;
use Symfony\UX\LiveComponent\Metadata\UrlMapping;

/**
 * Listado de documentos de los departamentos del usuario. Mientras alguno
 * de los visibles está en cola o procesándose, la plantilla activa el
 * sondeo (data-poll) y la tabla se vuelve a pintar cada 3 segundos; cuando
 * todos han terminado, el atributo desaparece y el sondeo se detiene.
 *
 * Los filtros y la página están en la URL: se conservan al recargar, al
 * volver desde un documento y al compartir el enlace.
 */
#[AsLiveComponent(route: 'documents_ux_live_component')]
#[IsGranted('ROLE_USER')]
final class DocumentTable extends AbstractController
{
    use DefaultActionTrait;

    public const array PAGE_SIZES = [25, 50, 100];

    /** Parámetros de la URL del listado. */
    public const array URL_PARAMS = ['q', 'status', 'department', 'page', 'per_page'];

    #[LiveProp(writable: true, onUpdated: 'resetPage', url: new UrlMapping(as: 'q'))]
    public string $query = '';

    /** Id del departamento o cadena vacía para todos los del usuario. */
    #[LiveProp(writable: true, onUpdated: 'resetPage', url: new UrlMapping(as: 'department'))]
    public string $departmentId = '';

    /** Valor de DocumentStatus o cadena vacía para no filtrar. */
    #[LiveProp(writable: true, onUpdated: 'resetPage', url: true)]
    public string $status = '';

    #[LiveProp(writable: true, url: true)]
    public int $page = 1;

    #[LiveProp(writable: true, onUpdated: 'keepPosition', url: new UrlMapping(as: 'per_page'))]
    public int $perPage = self::PAGE_SIZES[0];

    private ?DocumentPage $documents = null;

    public function __construct(
        private readonly QueryBus $queries,
        private readonly SecurityContextProvider $security,
        private readonly UserDepartments $departments,
    ) {
    }

    public function resetPage(): void
    {
        $this->page = 1;
    }

    /**
     * Con otro tamaño, la página que contiene el primer documento visible.
     */
    public function keepPosition(int $previousPerPage): void
    {
        $this->page = intdiv((max(1, $this->page) - 1) * $this->pageSize($previousPerPage), $this->pageSize($this->perPage)) + 1;
    }

    /**
     * Antes de enviar las props al navegador, para que lleven la página que se
     * muestra y no la pedida si está fuera de rango.
     */
    #[PreDehydrate]
    public function normalize(): void
    {
        $this->perPage = $this->pageSize($this->perPage);
        $this->page = $this->getDocuments()->page;
    }

    public function getDocuments(): DocumentPage
    {
        return $this->documents ??= $this->load();
    }

    private function load(): DocumentPage
    {
        $result = $this->find($this->page);

        // Fuera de rango, por la URL o porque ahora hay menos documentos.
        return $result->page <= $result->pageCount() ? $result : $this->find($result->pageCount());
    }

    private function find(int $page): DocumentPage
    {
        $actor = $this->security->current();
        // Las props llegan del navegador: un departamento ajeno se ignora (y
        // el read model tampoco lo devolvería).
        $departmentId = $actor->hasDepartment($this->departmentId) ? $this->departmentId : null;

        return $this->queries->ask(new ListDocuments($actor, new DocumentListCriteria(
            $this->query,
            $departmentId,
            '' === $this->status ? null : $this->status,
            $page,
            $this->pageSize($this->perPage),
        )));
    }

    private function pageSize(int $requested): int
    {
        return \in_array($requested, self::PAGE_SIZES, true) ? $requested : self::PAGE_SIZES[0];
    }

    /**
     * @return list<int>
     */
    public function getPageSizes(): array
    {
        return self::PAGE_SIZES;
    }

    /**
     * @return list<int|null>
     */
    public function getPageWindow(): array
    {
        $documents = $this->getDocuments();

        return PageWindow::around($documents->page, $documents->pageCount());
    }

    /**
     * Parámetros de la URL para esta misma lista en otra página, sin los que
     * tienen su valor por defecto.
     *
     * @return array<string, string|int>
     */
    public function urlParams(int $page): array
    {
        return array_filter([
            'q' => $this->query,
            'status' => $this->status,
            'department' => $this->departmentId,
            'page' => 1 === $page ? '' : $page,
            'per_page' => self::PAGE_SIZES[0] === $this->perPage ? '' : $this->perPage,
        ], static fn (string|int $value): bool => '' !== $value);
    }

    /**
     * @return list<DepartmentView>
     */
    public function getDepartments(): array
    {
        return $this->departments->of($this->security->current());
    }

    /**
     * @return array<string, string> valor => etiqueta, sin "deleted"
     */
    public function getStatusOptions(): array
    {
        $options = [];
        foreach (DocumentStatus::cases() as $status) {
            if (DocumentStatus::Deleted !== $status) {
                $options[$status->value] = DocumentLabels::status($status);
            }
        }

        return $options;
    }

    #[LiveAction]
    public function goToPage(#[LiveArg] int $page): void
    {
        $this->page = max(1, $page);
    }
}
