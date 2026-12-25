<?php

declare(strict_types=1);

namespace App\Controller;

use App\Repository\AdminUserRepository;
use App\Security\Passkeys;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Authentication\AuthenticationUtils;

class SecurityController extends AbstractController
{
    #[Route(path: '/login', name: 'app_login', methods: ['GET', 'POST'])]
    public function login(AuthenticationUtils $authenticationUtils, AdminUserRepository $admins, Request $request): Response
    {
        return $this->render('security/login.html.twig', [
            'showPassword' => $admins->offersPassword(),
            'showPasskey' => $admins->offersPasskey($request->getHost()),
            'last_username' => $authenticationUtils->getLastUsername(),
            'error' => $authenticationUtils->getLastAuthenticationError(),
        ]);
    }

    #[Route('/login/passkey/options', name: 'app_passkey_options', methods: ['POST'])]
    public function options(Request $request, Passkeys $passkeys): Response
    {
        if (!$this->isCsrfTokenValid('authenticate', $request->request->getString('_csrf_token'))) {
            throw $this->createAccessDeniedException();
        }

        return JsonResponse::fromJsonString($passkeys->options($request, null))->setPrivate()->setCache(['no_store' => true]);
    }

    #[Route('/login/passkey', name: 'app_passkey_login', methods: ['POST'])]
    public function passkeyLogin(): void
    {
        throw new \LogicException('Passkey login is handled by Symfony Security.');
    }

    #[Route(path: '/logout', name: 'app_logout', methods: ['POST'])]
    public function logout(): void
    {
        throw new \LogicException('Logout wird von Symfony Security verarbeitet.');
    }
}

