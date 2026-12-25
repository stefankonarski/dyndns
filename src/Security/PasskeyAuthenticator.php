<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\AdminUser;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;
use Symfony\Component\Security\Http\Authenticator\AbstractLoginFormAuthenticator;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\CsrfTokenBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;

final class PasskeyAuthenticator extends AbstractLoginFormAuthenticator
{
    public function __construct(private readonly Passkeys $passkeys, private readonly UrlGeneratorInterface $urls)
    {
    }

    public function supports(Request $request): bool
    {
        return $request->isMethod('POST') && 'app_passkey_login' === $request->attributes->get('_route');
    }

    protected function getLoginUrl(Request $request): string
    {
        return $this->urls->generate('app_login');
    }

    public function authenticate(Request $request): Passport
    {
        return new SelfValidatingPassport(new UserBadge('passkey', function () use ($request): AdminUser {
            try {
                return $this->passkeys->authenticate($request);
            } catch (\Exception) {
                throw new BadCredentialsException();
            }
        }), [new CsrfTokenBadge('authenticate', $request->request->getString('_csrf_token'))]);
    }

    public function onAuthenticationSuccess(Request $request, TokenInterface $token, string $firewallName): Response
    {
        return new RedirectResponse($this->urls->generate('app_dashboard'));
    }
}
