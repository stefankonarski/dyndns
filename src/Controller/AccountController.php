<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\AdminPasskey;
use App\Entity\AdminUser;
use App\Enum\LoginMethod;
use App\Security\AccountActivity;
use App\Security\RecoveryCodes;
use App\Security\AdminTotp;
use App\Security\Passkeys;
use Doctrine\ORM\EntityManagerInterface;
use Endroid\QrCode\QrCode;
use Endroid\QrCode\Writer\SvgWriter;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_ADMIN')]
#[Route('/admin/security')]
final class AccountController extends AbstractController
{
    #[Route('/passkey/options', name: 'app_register_options', methods: ['POST'])]
    public function options(Request $request, #[CurrentUser] AdminUser $admin, Passkeys $passkeys): Response
    {
        $this->checkCsrf($request);

        return JsonResponse::fromJsonString($passkeys->options($request, $admin))->setPrivate()->setCache(['no_store' => true]);
    }

    #[Route('', name: 'app_account', methods: ['GET', 'POST'])]
    public function account(
        Request $request,
        #[CurrentUser] AdminUser $admin,
        AdminTotp $totp,
        AccountActivity $activity,
        RecoveryCodes $codes,
        CsrfTokenManagerInterface $csrf,
        TokenStorageInterface $tokens,
        Passkeys $passkeys,
        UserPasswordHasherInterface $hasher,
        EntityManagerInterface $em,
        #[Autowire(service: 'limiter.admin_security')] RateLimiterFactory $limiter,
    ): Response {
        $current = $activity->current($tokens->getToken());
        $registered = $passkeys->registered($admin);
        $localKeys = array_filter($registered, static fn (AdminPasskey $key): bool => $key->host === $request->getHost());
        $session = $request->getSession();
        $pendingKey = 'totp_setup_'.$admin->getId();
        $pending = $session->get($pendingKey);
        $secret = is_array($pending) && ($pending['expires'] ?? 0) > time() && is_string($pending['secret'] ?? null)
            ? $pending['secret'] : null;
        if ($request->isMethod('POST')) {
            $this->checkCsrf($request);
            $action = $request->request->getString('action');
            if ('start' === $action && null === $admin->getTotpSecret()) {
                $session->set($pendingKey, ['secret' => $totp->generate(), 'expires' => time() + 600]);

                return $this->redirectToRoute('app_account');
            }
            if ('cancel' === $action) {
                $session->remove($pendingKey);

                return $this->redirectToRoute('app_account');
            }

            $limit = $limiter->create((string) $admin->getId());
            $code = $request->request->getString('_otp');
            if (!$limit->consume()->isAccepted()) {
                $this->addFlash('error', 'Zu viele Versuche. Bitte warte eine Minute.');
            } elseif (!$hasher->isPasswordValid($admin, $request->request->getString('password'))
                || !$totp->verify($admin, $code)) {
                $activity->log($admin, 'Bestätigung einer Sicherheitsänderung fehlgeschlagen');
                $this->addFlash('error', 'Passwort oder App-Code ungültig. Verwende einen neuen Code.');
            } else {
                $version = $admin->getSecurityVersion();
                $revoke = null;
                if ('codes' === $action) {
                    $admin->invalidateOtherSessions();
                    $message = 'Neue Wiederherstellungscodes erstellt';
                } elseif ('revoke' === $action) {
                    $revoke = $request->request->getString('id');
                    $message = 'Andere Sitzung beendet';
                } elseif ('rename' === $action) {
                    $key = $em->find(AdminPasskey::class, $request->request->getString('id'));
                    if (null === $key || $key->admin->getId() !== $admin->getId()) {
                        throw $this->createNotFoundException();
                    }
                    $key->label = mb_substr(trim($request->request->getString('label')), 0, 60);
                    $message = 'Passkey umbenannt';
                } elseif ('login_method' === $action) {
                    $method = LoginMethod::tryFrom($request->request->getString('method'));
                    if (null === $method || (LoginMethod::Passkey === $method && [] === $localKeys)) {
                        $this->addFlash('error', 'Für die Anmeldung ohne Passwort brauchst du einen Passkey auf dieser Domain.');

                        return $this->redirectToRoute('app_account');
                    }
                    $admin->setLoginMethod($method);
                    $message = 'Anmeldemethode gespeichert.';
                } elseif ('enable' === $action && null !== $secret && $totp->activate($admin, $secret, $code)) {
                    $session->remove($pendingKey);
                    $message = 'Authenticator aktiviert. Verwende beim nächsten Login einen neuen Code.';
                } elseif ('disable' === $action && null !== $admin->getTotpSecret()) {
                    $admin->configureTotp(null, null);
                    $message = 'Authenticator deaktiviert.';
                } elseif ('register' === $action) {
                    try {
                        $passkeys->register($request, $admin);
                    } catch (\Exception) {
                        $this->addFlash('error', 'Der Passkey konnte nicht registriert werden. Bitte versuche es erneut.');

                        return $this->redirectToRoute('app_account');
                    }
                    $admin->invalidateOtherSessions();
                    $message = 'Passkey hinzugefügt.';
                } elseif ('remove' === $action) {
                    $key = $em->find(AdminPasskey::class, $request->request->getString('id'));
                    if (null === $key || $key->admin->getId() !== $admin->getId()) {
                        throw $this->createNotFoundException();
                    }
                    if (LoginMethod::Passkey === $admin->getLoginMethod() && count($localKeys) <= 1 && $key->host === $request->getHost()) {
                        $this->addFlash('error', 'Aktiviere zuerst die Passwortanmeldung oder füge einen weiteren Passkey für diese Domain hinzu.');

                        return $this->redirectToRoute('app_account');
                    }
                    $em->remove($key);
                    $admin->invalidateOtherSessions();
                    $message = 'Passkey entfernt.';
                } else {
                    $this->addFlash('error', 'Ungültiger Code oder Einrichtung abgelaufen.');

                    return $this->redirectToRoute('app_account');
                }
                $print = $em->getConnection()->transactional(function () use ($admin, $em, $codes, $action, $activity, $current, $version, $message, $revoke): array {
                    $activity->guardVersion($admin, $version);
                    if (null !== $revoke && ($revoke === $current || !$activity->end($admin, $revoke))) {
                        throw $this->createNotFoundException();
                    }
                    $print = 'codes' === $action ? $codes->replace($admin) : [];
                    $em->flush();
                    if ($version !== $admin->getSecurityVersion()) {
                        $activity->endOthers($admin, $current);
                    }
                    $activity->log($admin, $message, true);

                    return $print;
                });
                $limit->reset();
                $session->migrate(true);
                if ([] !== $print) {
                    $csrf->removeToken('account');
                    return $this->render('security/print.html.twig', ['codes' => $print])->setPrivate()->setCache(['no_store' => true]);
                }
                $this->addFlash('success', $message);
            }

            return $this->redirectToRoute('app_account');
        }

        if (null !== $admin->getTotpSecret() || null === $secret) {
            $session->remove($pendingKey);
            $secret = null;
        }
        $qr = null === $secret ? null : (new SvgWriter())->write(new QrCode($totp->provisioningUri($admin, $secret), size: 260, margin: 24))->getDataUri();

        return $this->render('security/account.html.twig', [
            'enabled' => null !== $admin->getTotpSecret(), 'qr' => $qr, 'secret' => $secret,
            'passkeys' => $registered,
            'remaining' => $codes->remaining($admin),
            'sessions' => $activity->sessions($admin),
            'current' => $current,
            'history' => $activity->history($admin),
            'localKeyCount' => count($localKeys),
            'method' => $admin->getLoginMethod()->value,
        ])->setPrivate()->setCache(['no_store' => true]);
    }

    private function checkCsrf(Request $request): void
    {
        if (!$this->isCsrfTokenValid('account', $request->request->getString('_csrf_token'))) {
            throw $this->createAccessDeniedException();
        }
    }
}
