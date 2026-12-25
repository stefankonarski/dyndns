<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\AdminUser;
use Scheb\TwoFactorBundle\Security\Authentication\Token\TwoFactorTokenInterface;
use Scheb\TwoFactorBundle\Security\TwoFactor\AuthenticationContextInterface;
use Scheb\TwoFactorBundle\Security\TwoFactor\Provider\DefaultTwoFactorFormRenderer;
use Scheb\TwoFactorBundle\Security\TwoFactor\Provider\TwoFactorFormRendererInterface;
use Scheb\TwoFactorBundle\Security\TwoFactor\Provider\TwoFactorProviderInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;
use Twig\Environment;

final readonly class AppCodeProvider implements TwoFactorProviderInterface
{
    public function __construct(
        private AdminTotp $totp,
        private Environment $twig,
        private UrlGeneratorInterface $urls,
    ) {
    }

    public function beginAuthentication(AuthenticationContextInterface $context): bool
    {
        $admin = $context->getUser();

        return $admin instanceof AdminUser && null !== $admin->getTotpSecret();
    }

    public function needsPreparation(): bool
    {
        return false;
    }

    public function prepareAuthentication(object $user): void
    {
        // The authenticator app generates the code locally.
    }

    public function validateAuthenticationCode(object $user, #[\SensitiveParameter] string $authenticationCode): bool
    {
        return $user instanceof AdminUser && null !== $user->getTotpSecret() && $this->totp->verify($user, $authenticationCode);
    }

    public function getFormRenderer(): TwoFactorFormRendererInterface
    {
        return new DefaultTwoFactorFormRenderer($this->twig, 'security/code.html.twig');
    }

    #[AsEventListener]
    public function redirectToCode(LoginSuccessEvent $event): void
    {
        if ($event->getAuthenticatedToken() instanceof TwoFactorTokenInterface) {
            $event->setResponse(new RedirectResponse($this->urls->generate('2fa_login')));
        }
    }
}
