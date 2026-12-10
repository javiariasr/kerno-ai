<?php

declare(strict_types=1);

namespace App\IdentityAccess\Infrastructure\Http\Controller;

use App\IdentityAccess\Application\Security\SecurityContext;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class AccountController extends AbstractController
{
    /**
     * Destino tras el login: muestra el contexto de seguridad resuelto en esta
     * petición.
     */
    #[Route('/cuenta', name: 'identity_account', methods: ['GET'])]
    public function __invoke(SecurityContext $context): Response
    {
        return $this->render('@IdentityAccess/security/account.html.twig', ['context' => $context]);
    }
}
