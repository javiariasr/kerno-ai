<?php

declare(strict_types=1);

namespace App\DocumentIngestion\Infrastructure\Ui\Component;

use App\DocumentIngestion\Application\Query\Source\FolderMappingReadModel;
use App\DocumentIngestion\Application\Query\Source\FolderMappingView;
use App\DocumentIngestion\Application\Query\Source\TrackedFilePage;
use App\DocumentIngestion\Domain\Source\TrackedFileStatus;
use App\IdentityAccess\Application\Security\SecurityContextProvider;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveAction;
use Symfony\UX\LiveComponent\Attribute\LiveArg;
use Symfony\UX\LiveComponent\Attribute\LiveProp;
use Symfony\UX\LiveComponent\DefaultActionTrait;

/**
 * Vinculaciones de los departamentos del responsable. Mientras alguna
 * sincroniza o tiene importaciones en cola, la tabla se repinta cada 3
 * segundos. Las acciones de cada fila son formularios normales contra
 * SourceController (CSRF y redirección); aquí solo se despliega el detalle
 * de archivos con incidencias.
 */
#[AsLiveComponent(route: 'documents_ux_live_component')]
#[IsGranted('ROLE_MANAGER')]
final class FolderMappingTable extends AbstractController
{
    use DefaultActionTrait;

    public const int FILES_PER_PAGE = 20;

    /** @var array<string, list<TrackedFileStatus>> */
    private const array FILTERS = [
        'issues' => [
            TrackedFileStatus::ImportFailed,
            TrackedFileStatus::Duplicate,
            TrackedFileStatus::SkippedUnsupported,
            TrackedFileStatus::SkippedTooLarge,
            TrackedFileStatus::SkippedExportTooLarge,
        ],
        'import_failed' => [TrackedFileStatus::ImportFailed],
        'duplicate' => [TrackedFileStatus::Duplicate],
        'skipped' => [TrackedFileStatus::SkippedUnsupported, TrackedFileStatus::SkippedTooLarge, TrackedFileStatus::SkippedExportTooLarge],
        'all' => [],
    ];

    /** Vinculación con el detalle desplegado, o cadena vacía. */
    #[LiveProp(writable: true, onUpdated: 'resetFiles')]
    public string $expanded = '';

    #[LiveProp(writable: true, onUpdated: 'resetFiles')]
    public string $filter = 'issues';

    #[LiveProp(writable: true)]
    public int $filesPage = 1;

    public function __construct(
        private readonly FolderMappingReadModel $mappings,
        private readonly SecurityContextProvider $security,
    ) {
    }

    public function resetFiles(): void
    {
        $this->filesPage = 1;
    }

    /**
     * @return list<FolderMappingView>
     */
    public function getMappings(): array
    {
        return $this->mappings->list($this->security->current());
    }

    public function getCurrentUserId(): string
    {
        return $this->security->current()->userId;
    }

    /**
     * Las props llegan del navegador: una vinculación ajena devuelve una
     * página vacía porque el read model filtra por el SecurityContext.
     */
    public function getFiles(): ?TrackedFilePage
    {
        if ('' === $this->expanded) {
            return null;
        }

        return $this->mappings->trackedFiles(
            $this->security->current(),
            $this->expanded,
            self::FILTERS[$this->filter] ?? self::FILTERS['issues'],
            max(1, $this->filesPage),
            self::FILES_PER_PAGE,
        );
    }

    /**
     * @return array<string, string>
     */
    public function getFilterOptions(): array
    {
        return [
            'issues' => 'Con incidencias',
            'import_failed' => 'Con error',
            'duplicate' => 'Duplicados',
            'skipped' => 'Omitidos',
            'all' => 'Todos',
        ];
    }

    #[LiveAction]
    public function toggle(#[LiveArg] string $mappingId): void
    {
        $this->expanded = $this->expanded === $mappingId ? '' : $mappingId;
        $this->resetFiles();
    }

    #[LiveAction]
    public function goToFilesPage(#[LiveArg] int $page): void
    {
        $this->filesPage = max(1, $page);
    }
}
