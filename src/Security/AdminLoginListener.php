<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\AdminUser;
use App\Enum\LoginMethod;
use Scheb\TwoFactorBundle\Security\Authentication\Token\TwoFactorTokenInterface;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;
use Symfony\Component\Security\Http\Event\LoginFailureEvent;
use Symfony\Component\Security\Http\Event\LogoutEvent;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;
use Symfony\Component\Security\Http\Authenticator\Passport\Credentials\PasswordCredentials;
use Symfony\Component\Security\Http\Event\CheckPassportEvent;
use Symfony\Component\Security\Http\Event\CheckRefreshedUserEvent;

final class AdminLoginListener
{
    public function __construct(private readonly AccountActivity $activity)
    {
    }

    #[AsEventListener]
    public function onSuccess(LoginSuccessEvent $event): void
    {
        $token = $event->getAuthenticatedToken();
        $admin = $token->getUser();
        if (!$admin instanceof AdminUser) {
            return;
        }
        $method = match ($event->getRequest()->attributes->get('_route')) {
            'app_passkey_login' => 'Passkey',
            '2fa_login_check' => 'App-Code',
            default => 'Passwort',
        };
        if ($token instanceof TwoFactorTokenInterface) {
            $this->activity->log($admin, $method.' bestätigt, App-Code ausstehend');

            return;
        }
        $this->activity->start($admin, $token);
        $this->activity->log($admin, 'Anmeldung erfolgreich ('.$method.')');
    }

    #[AsEventListener]
    public function onFailure(LoginFailureEvent $event): void
    {
        $this->activity->log(null, match ($event->getRequest()->attributes->get('_route')) {
            'app_passkey_login' => 'Passkey-Anmeldung fehlgeschlagen',
            '2fa_login_check' => 'App-Code abgelehnt',
            default => 'Passwortanmeldung fehlgeschlagen',
        });
    }

    #[AsEventListener]
    public function onLogout(LogoutEvent $event): void
    {
        $admin = $event->getToken()?->getUser();
        $id = $this->activity->current($event->getToken());
        if ($admin instanceof AdminUser && null !== $id && $this->activity->end($admin, $id)) {
            $this->activity->log($admin, 'Abgemeldet');
        }
    }

    #[AsEventListener(priority: -10)]
    public function checkPasswordLogin(CheckPassportEvent $event): void
    {
        $admin = $event->getPassport()->getUser();
        if ($admin instanceof AdminUser && LoginMethod::Passkey === $admin->getLoginMethod()
            && $event->getPassport()->hasBadge(PasswordCredentials::class)) {
            throw new BadCredentialsException();
        }
    }

    #[AsEventListener]
    public function checkSession(CheckRefreshedUserEvent $event): void
    {
        $before = $event->getOriginalUser();
        $after = $event->getRefreshedUser();
        if ($before instanceof AdminUser && $after instanceof AdminUser && $before->getSecurityVersion() !== $after->getSecurityVersion()) {
            $event->setUserChanged(true);
        } elseif ($after instanceof AdminUser && !$event->isUserChanged() && !$event->getToken() instanceof TwoFactorTokenInterface
            && !$this->activity->refresh($after, $event->getToken())) {
            $event->setUserChanged(true);
        }
    }
}
