<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\AdminUser;
use App\Enum\LoginMethod;
use App\Repository\AdminUserRepository;
use App\Security\AccountActivity;
use App\Security\AdminTotp;
use App\Security\Passkeys;
use App\Security\RecoveryCodes;
use Doctrine\ORM\EntityManagerInterface;
use Endroid\QrCode\QrCode;
use Endroid\QrCode\Writer\SvgWriter;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/login/recovery')]
final class RecoveryController extends AbstractController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly AccountActivity $activity,
        private readonly Passkeys $keys,
        private readonly AdminTotp $totp,
        #[Autowire(service: 'limiter.recovery')] private readonly RateLimiterFactory $limiter,
    ) {
    }

    #[Route('', name: 'app_recovery', methods: ['GET', 'POST'])]
    public function begin(Request $request, AdminUserRepository $admins, UserPasswordHasherInterface $hasher, RecoveryCodes $codes): Response
    {
        if (null !== $this->getUser()) {
            return $this->redirectToRoute('app_dashboard');
        }
        if ($request->isMethod('GET')) {
            return $this->render('security/recover.html.twig', [
                'passkey' => $admins->offersPasskey($request->getHost()),
            ])->setPrivate()->setCache(['no_store' => true]);
        }

        $this->checkCsrf($request, 'authenticate');
        $ip = $this->limiter->create('ip-'.$request->getClientIp());
        if (!$ip->consume()->isAccepted()) {
            throw new TooManyRequestsHttpException(300);
        }

        $input = $request->request;
        $byKey = $input->has('credential');
        if ($byKey) {
            try {
                $admin = $this->keys->authenticate($request);
            } catch (\Exception) {
                $admin = null;
            }
        } else {
            $email = mb_strtolower(trim($input->getString('email')));
            $admin = $admins->findOneBy(['email' => $email]);
            if (!$this->limiter->create('email-'.hash('sha256', $email))->consume()->isAccepted()) {
                return $this->failed();
            }
            // Deliberately separate from form_login. A password here can never create a login token.
            if (null === $admin || !$hasher->isPasswordValid($admin, $input->getString('password'))) {
                $admin = null;
            }
        }

        if (null === $admin || !$this->limiter->create('account-'.$admin->getId())->consume()->isAccepted()) {
            return $this->failed();
        }

        $replaceKey = !$byKey && LoginMethod::Password !== $admin->getLoginMethod()
            && (LoginMethod::Passkey === $admin->getLoginMethod() || $input->getBoolean('replace_key') || null === $admin->getTotpSecret());
        $replaceApp = null !== $admin->getTotpSecret();
        if (!$replaceKey && !$replaceApp) {
            return $this->failed();
        }

        $accepted = $this->em->getConnection()->transactional(function () use ($admin, $codes, $input): bool {
            if (!$codes->consume($admin, $input->getString('code'))) {
                return false;
            }
            $admin->invalidateOtherSessions();
            $this->activity->endOthers($admin);
            $this->activity->log($admin, 'Wiederherstellungscode eingelöst, alle Sitzungen beendet', true);
            $this->em->flush();

            return true;
        });
        if (!$accepted) {
            return $this->failed();
        }

        $session = $request->getSession();
        $session->invalidate();
        $session->set('recovery', [
            'id' => $admin->getId(), 'version' => $admin->getSecurityVersion(), 'expires' => time() + 600,
            'origin' => $request->getSchemeAndHttpHost(), 'key' => $replaceKey,
            'secret' => $replaceApp ? $this->totp->generate() : null,
        ]);

        return $this->redirectToRoute('app_recovery_setup');
    }

    private function failed(): Response
    {
        $this->activity->log(null, 'Wiederherstellung abgelehnt');
        $this->addFlash('error', 'Wiederherstellung fehlgeschlagen. Prüfe deine Anmeldedaten und den Einmalcode.');

        return $this->redirectToRoute('app_recovery');
    }

    #[Route('/setup', name: 'app_recovery_setup', methods: ['GET', 'POST'])]
    #[Route('/options', name: 'app_recovery_options', methods: ['POST'])]
    public function setup(Request $request): Response
    {
        $session = $request->getSession();
        $grant = $session->get('recovery');
        if (null !== $this->getUser() || !is_array($grant) || ($grant['expires'] ?? 0) <= time()
            || ($grant['origin'] ?? null) !== $request->getSchemeAndHttpHost()
            || !is_int($grant['id'] ?? null)
            || null === ($admin = $this->em->find(AdminUser::class, $grant['id']))
            || $admin->getSecurityVersion() !== ($grant['version'] ?? null)) {
            $session->remove('recovery');

            return $this->redirectToRoute('app_login');
        }
        $replaceKey = true === ($grant['key'] ?? null);
        $secret = $grant['secret'] ?? null;
        if ($request->isMethod('GET')) {
            $qr = is_string($secret) ? (new SvgWriter())->write(new QrCode($this->totp->provisioningUri($admin, $secret), size: 260, margin: 24))->getDataUri() : null;

            return $this->render('security/reset.html.twig', [
                'qr' => $qr, 'secret' => $secret, 'key' => $replaceKey,
            ])->setPrivate()->setCache(['no_store' => true]);
        }
        $this->checkCsrf($request, 'recovery_setup');
        if ($request->request->has('cancel')) {
            $session->invalidate();

            return $this->redirectToRoute('app_login');
        }
        if ('app_recovery_options' === $request->attributes->get('_route')) {
            if (!$replaceKey) {
                throw $this->createAccessDeniedException();
            }

            return JsonResponse::fromJsonString($this->keys->options($request, $admin))->setPrivate()->setCache(['no_store' => true]);
        }

        $version = $admin->getSecurityVersion();
        if (!$this->limiter->create('setup-'.$admin->getId())->consume()->isAccepted()) {
            throw new TooManyRequestsHttpException(300);
        }
        if (null !== $admin->getTotpSecret()) {
            if (!is_string($secret) || !$this->totp->replace($admin, $secret, $request->request->getString('_otp'))) {
                $this->addFlash('error', 'Prüfe den Code der neu eingerichteten App.');

                return $this->redirectToRoute('app_recovery_setup');
            }
        }
        if ($replaceKey) {
            if (!$request->request->getBoolean('confirm_keys')) {
                throw $this->createAccessDeniedException();
            }
            $oldKeys = $this->keys->registered($admin);
            try {
                $this->keys->register($request, $admin);
            } catch (\Exception) {
                $this->addFlash('error', 'Registrierung fehlgeschlagen. Bitte versuche es erneut.');

                return $this->redirectToRoute('app_recovery_setup');
            }
            foreach ($oldKeys as $oldKey) {
                $this->em->remove($oldKey);
            }
        }

        $this->em->getConnection()->transactional(function () use ($admin, $version, $replaceKey): void {
            $this->activity->guardVersion($admin, $version);
            $admin->invalidateOtherSessions();
            $this->activity->endOthers($admin);
            $this->em->flush();
            $this->activity->log($admin, $replaceKey ? 'Wiederherstellung abgeschlossen, bisherige Passkeys ersetzt' : 'Authenticator wiederhergestellt', true);
        });
        $session->invalidate();
        $this->addFlash('success', 'Wiederherstellung abgeschlossen. Melde dich neu an und verwende bei aktiver App den nächsten Code.');

        return $this->redirectToRoute('app_login');
    }

    private function checkCsrf(Request $request, string $id): void
    {
        if (!$this->isCsrfTokenValid($id, $request->request->getString('_csrf_token'))) {
            throw $this->createAccessDeniedException();
        }
    }
}
