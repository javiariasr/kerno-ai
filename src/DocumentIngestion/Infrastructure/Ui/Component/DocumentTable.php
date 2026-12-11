<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Infrastructure\Ui\Component;

use App\DocumentIngestion\Application\Query\DocumentListCriteria;
use App\DocumentIngestion\Application\Query\DocumentPage;
use App\DocumentIngestion\Application\Query\ListDocuments;
use App\DocumentIngestion\Domain\Document\DocumentStatus;
use App\DocumentIngestion\Infrastructure\Ui\DocumentLabels;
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
use Symfony\UX\LiveComponent\DefaultActionTrait;

/**
 * Listado de documentos de los departamentos del usuario. Mientras alguno
 * de los visibles está en cola o procesándose, la plantilla activa el
 * sondeo (data-poll) y la tabla se vuelve a pintar cada 3 segundos; cuando
 * todos han terminado, el atributo desaparece y el sondeo se detiene.
 */
#[AsLiveComponent(route: 'documents_ux_live_component')]
#[IsGranted('ROLE_USER')]
final class DocumentTable extends AbstractController
{
    use DefaultActionTrait;

    public const int PER_PAGE = 25;

    #[LiveProp(writable: true, onUpdated: 'resetPage')]
    public string $query = '';

    /** Id del departamento o cadena vacía para todos los del usuario. */
    #[LiveProp(writable: true, onUpdated: 'resetPage')]
    public string $departmentId = '';

    /** Valor de DocumentStatus o cadena vacía para no filtrar. */
    #[LiveProp(writable: true, onUpdated: 'resetPage')]
    public string $status = '';

    #[LiveProp(writable: true)]
    public int $page = 1;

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

    public function getDocuments(): DocumentPage
    {
        $actor = $this->security->current();
        // Las props llegan del navegador: un departamento ajeno se ignora (y
        // el read model tampoco lo devolvería).
        $departmentId = $actor->hasDepartment($this->departmentId) ? $this->departmentId : null;

        return $this->queries->ask(new ListDocuments($actor, new DocumentListCriteria(
            $this->query,
            $departmentId,
            '' === $this->status ? null : $this->status,
            max(1, $this->page),
            self::PER_PAGE,
        )));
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
