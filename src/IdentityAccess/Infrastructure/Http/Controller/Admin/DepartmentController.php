<?php

declare(strict_types=1);

namespace App\IdentityAccess\Infrastructure\Http\Controller\Admin;

use App\IdentityAccess\Application\Department\Command\CreateDepartment;
use App\IdentityAccess\Application\Department\Command\UpdateDepartment;
use App\IdentityAccess\Application\Department\Query\GetDepartment;
use App\IdentityAccess\Application\Department\View\DepartmentView;
use App\IdentityAccess\Application\Security\SecurityContext;
use App\IdentityAccess\Domain\Department\Exception\DepartmentCodeAlreadyInUse;
use App\IdentityAccess\Domain\Department\Exception\DepartmentNotFound;
use App\IdentityAccess\Domain\Department\Exception\InvalidDepartmentCode;
use App\IdentityAccess\Domain\Department\Exception\InvalidDepartmentName;
use App\IdentityAccess\Infrastructure\Ui\Form\DepartmentType;
use App\IdentityAccess\Infrastructure\Ui\Form\Model\DepartmentFormModel;
use App\Shared\Application\Bus\CommandBus;
use App\Shared\Application\Bus\QueryBus;
use App\Shared\Application\Id\IdGenerator;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_ADMIN')]
#[Route('/admin/departments')]
final class DepartmentController extends AbstractController
{
    public function __construct(
        private readonly CommandBus $commands,
        private readonly QueryBus $queries,
        private readonly IdGenerator $ids,
    ) {
    }

    #[Route('', name: 'admin_departments', methods: ['GET'])]
    public function index(): Response
    {
        return $this->render('@IdentityAccess/admin/department/index.html.twig');
    }

    #[Route('/new', name: 'admin_departments_new', methods: ['GET', 'POST'])]
    public function new(Request $request, SecurityContext $actor): Response
    {
        $model = new DepartmentFormModel();
        $form = $this->createForm(DepartmentType::class, $model);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            try {
                $this->commands->dispatch(new CreateDepartment($actor, $this->ids->next(), (string) $model->code, (string) $model->name));
                $this->addFlash('success', \sprintf('Departamento %s creado.', $model->code));

                return $this->redirectToRoute('admin_departments', status: Response::HTTP_SEE_OTHER);
            } catch (DepartmentCodeAlreadyInUse) {
                $form->get('code')->addError(new FormError('Ya existe un departamento con ese código.'));
            } catch (InvalidDepartmentCode $e) {
                $form->get('code')->addError(new FormError($e->getMessage()));
            } catch (InvalidDepartmentName $e) {
                $form->get('name')->addError(new FormError($e->getMessage()));
            }
        }

        // render() responde 422 si el formulario se envió con errores.
        return $this->render('@IdentityAccess/admin/department/new.html.twig', ['form' => $form]);
    }

    #[Route('/{id}/edit', name: 'admin_departments_edit', requirements: ['id' => Requirement::UUID], methods: ['GET', 'POST'])]
    public function edit(Request $request, SecurityContext $actor, string $id): Response
    {
        $department = $this->department($actor, $id);
        $model = DepartmentFormModel::fromView($department);
        $form = $this->createForm(DepartmentType::class, $model, ['is_edit' => true]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            try {
                $this->commands->dispatch(new UpdateDepartment($actor, $department->id, (string) $model->name));
                $this->addFlash('success', \sprintf('Departamento %s actualizado.', $department->code));

                return $this->redirectToRoute('admin_departments', status: Response::HTTP_SEE_OTHER);
            } catch (InvalidDepartmentName $e) {
                $form->get('name')->addError(new FormError($e->getMessage()));
            }
        }

        return $this->render('@IdentityAccess/admin/department/edit.html.twig', [
            'department' => $department,
            'form' => $form,
        ]);
    }

    private function department(SecurityContext $actor, string $id): DepartmentView
    {
        try {
            return $this->queries->ask(new GetDepartment($actor, $id));
        } catch (DepartmentNotFound $e) {
            throw $this->createNotFoundException('Departamento no encontrado.', $e);
        }
    }
}
