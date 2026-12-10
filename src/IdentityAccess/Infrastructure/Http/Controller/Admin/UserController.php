<?php

declare(strict_types=1);

namespace App\IdentityAccess\Infrastructure\Http\Controller\Admin;

use App\IdentityAccess\Application\Department\Query\ListDepartments;
use App\IdentityAccess\Application\Security\Exception\AccessDenied;
use App\IdentityAccess\Application\Security\SecurityContext;
use App\IdentityAccess\Application\User\Command\RegisterUser;
use App\IdentityAccess\Application\User\Command\ResetUserPassword;
use App\IdentityAccess\Application\User\Command\UpdateUserProfile;
use App\IdentityAccess\Application\User\Query\GetUser;
use App\IdentityAccess\Application\User\View\UserView;
use App\IdentityAccess\Domain\Department\Exception\DepartmentInactive;
use App\IdentityAccess\Domain\Department\Exception\DepartmentNotFound;
use App\IdentityAccess\Domain\User\Exception\EmailAlreadyInUse;
use App\IdentityAccess\Domain\User\Exception\InvalidEmail;
use App\IdentityAccess\Domain\User\Exception\InvalidFullName;
use App\IdentityAccess\Domain\User\Exception\InvalidRole;
use App\IdentityAccess\Domain\User\Exception\PasswordTooWeak;
use App\IdentityAccess\Domain\User\Exception\UserNotFound;
use App\IdentityAccess\Infrastructure\Ui\Form\DepartmentChoices;
use App\IdentityAccess\Infrastructure\Ui\Form\Model\UserFormModel;
use App\IdentityAccess\Infrastructure\Ui\Form\PasswordResetType;
use App\IdentityAccess\Infrastructure\Ui\Form\UserCreateType;
use App\IdentityAccess\Infrastructure\Ui\Form\UserEditType;
use App\Shared\Application\Bus\CommandBus;
use App\Shared\Application\Bus\QueryBus;
use App\Shared\Application\Id\IdGenerator;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_ADMIN')]
#[Route('/admin/users')]
final class UserController extends AbstractController
{
    public function __construct(
        private readonly CommandBus $commands,
        private readonly QueryBus $queries,
        private readonly IdGenerator $ids,
    ) {
    }

    #[Route('', name: 'admin_users', methods: ['GET'])]
    public function index(): Response
    {
        return $this->render('@IdentityAccess/admin/user/index.html.twig');
    }

    #[Route('/new', name: 'admin_users_new', methods: ['GET', 'POST'])]
    public function new(Request $request, SecurityContext $actor): Response
    {
        $model = new UserFormModel();
        $form = $this->createForm(UserCreateType::class, $model, [
            'department_choices' => DepartmentChoices::of($this->queries->ask(new ListDepartments($actor, includeInactive: false))),
        ]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            try {
                $this->commands->dispatch(new RegisterUser(
                    $actor,
                    $this->ids->next(),
                    (string) $model->email,
                    (string) $model->fullName,
                    (string) $model->role,
                    (string) $model->plainPassword,
                    $model->departmentIds,
                ));
                $this->addFlash('success', \sprintf('Usuario %s creado.', $model->email));

                return $this->redirectToRoute('admin_users', status: Response::HTTP_SEE_OTHER);
            } catch (EmailAlreadyInUse) {
                $form->get('email')->addError(new FormError('Ya existe un usuario con ese email.'));
            } catch (InvalidEmail $e) {
                $form->get('email')->addError(new FormError($e->getMessage()));
            } catch (InvalidFullName $e) {
                $form->get('fullName')->addError(new FormError($e->getMessage()));
            } catch (InvalidRole $e) {
                $form->get('role')->addError(new FormError($e->getMessage()));
            } catch (PasswordTooWeak $e) {
                $form->get('plainPassword')->get('first')->addError(new FormError($e->getMessage()));
            } catch (DepartmentInactive|DepartmentNotFound $e) {
                $form->get('departmentIds')->addError(new FormError($e->getMessage()));
            }
        }

        return $this->render('@IdentityAccess/admin/user/new.html.twig', ['form' => $form]);
    }

    #[Route('/{id}/edit', name: 'admin_users_edit', requirements: ['id' => Requirement::UUID], methods: ['GET', 'POST'])]
    public function edit(Request $request, SecurityContext $actor, string $id): Response
    {
        $user = $this->user($actor, $id);
        $model = UserFormModel::fromView($user);
        $form = $this->createForm(UserEditType::class, $model);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            try {
                $this->commands->dispatch(new UpdateUserProfile($actor, $user->id, (string) $model->fullName, (string) $model->role));
                $this->addFlash('success', \sprintf('Usuario %s actualizado.', $user->email));

                return $this->redirectToRoute('admin_users_edit', ['id' => $user->id], Response::HTTP_SEE_OTHER);
            } catch (InvalidFullName $e) {
                $form->get('fullName')->addError(new FormError($e->getMessage()));
            } catch (InvalidRole|AccessDenied $e) {
                // AccessDenied aquí solo puede ser el intento de quitarse
                // el rol de administrador a uno mismo.
                $form->get('role')->addError(new FormError($e->getMessage()));
            }
        }

        return $this->renderEdit($user, $form, $this->createForm(PasswordResetType::class));
    }

    #[Route('/{id}/password', name: 'admin_users_password', requirements: ['id' => Requirement::UUID], methods: ['POST'])]
    public function resetPassword(Request $request, SecurityContext $actor, string $id): Response
    {
        $user = $this->user($actor, $id);
        $passwordForm = $this->createForm(PasswordResetType::class);
        $passwordForm->handleRequest($request);

        if ($passwordForm->isSubmitted() && $passwordForm->isValid()) {
            $plainPassword = $passwordForm->get('plainPassword')->getData();
            try {
                $this->commands->dispatch(new ResetUserPassword($actor, $user->id, \is_string($plainPassword) ? $plainPassword : ''));
                $this->addFlash('success', 'Contraseña actualizada.');

                return $this->redirectToRoute('admin_users_edit', ['id' => $user->id], Response::HTTP_SEE_OTHER);
            } catch (PasswordTooWeak $e) {
                $passwordForm->get('plainPassword')->get('first')->addError(new FormError($e->getMessage()));
            }
        }

        return $this->renderEdit($user, $this->createForm(UserEditType::class, UserFormModel::fromView($user)), $passwordForm);
    }

    private function renderEdit(UserView $user, FormInterface $profileForm, FormInterface $passwordForm): Response
    {
        return $this->render('@IdentityAccess/admin/user/edit.html.twig', [
            'user' => $user,
            'form' => $profileForm,
            'password_form' => $passwordForm,
        ]);
    }

    private function user(SecurityContext $actor, string $id): UserView
    {
        try {
            return $this->queries->ask(new GetUser($actor, $id));
        } catch (UserNotFound $e) {
            throw $this->createNotFoundException('Usuario no encontrado.', $e);
        }
    }
}
