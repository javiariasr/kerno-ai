<?php

declare(strict_types=1);

namespace App\IdentityAccess\Infrastructure\Http\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Authentication\AuthenticationUtils;

final class SecurityController extends AbstractController
{
    /**
     * GET muestra el formulario; el POST lo procesa form_login del firewall.
     */
    #[Route('/login', name: 'identity_login', methods: ['GET', 'POST'])]
    public function login(AuthenticationUtils $authenticationUtils): Response
    {
        if (null !== $this->getUser()) {
            return $this->redirectToRoute('identity_account');
        }

        return $this->render('@IdentityAccess/security/login.html.twig', [
            'last_username' => $authenticationUtils->getLastUsername(),
            'error' => $authenticationUtils->getLastAuthenticationError(),
        ]);
    }

    /**
     * El firewall intercepta esta ruta antes de llegar aquí.
     */
    #[Route('/logout', name: 'identity_logout', methods: ['GET'])]
    public function logout(): never
    {
        throw new \LogicException('La ruta /logout la gestiona el firewall.');
    }
}
