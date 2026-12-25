<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\AdminPasskey;
use App\Entity\AdminUser;
use App\Enum\LoginMethod;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Serializer\SerializerInterface;
use Webauthn\AttestationStatement\AttestationStatementSupportManager;
use Webauthn\AttestationStatement\NoneAttestationStatementSupport;
use Webauthn\AuthenticatorAssertionResponse;
use Webauthn\AuthenticatorAssertionResponseValidator;
use Webauthn\AuthenticatorAttestationResponse;
use Webauthn\AuthenticatorAttestationResponseValidator;
use Webauthn\AuthenticatorSelectionCriteria;
use Webauthn\CeremonyStep\CeremonyStepManagerFactory;
use Webauthn\CredentialRecord;
use Webauthn\Denormalizer\WebauthnSerializerFactory;
use Webauthn\PublicKeyCredential;
use Webauthn\PublicKeyCredentialCreationOptions;
use Webauthn\PublicKeyCredentialParameters;
use Webauthn\PublicKeyCredentialRequestOptions;
use Webauthn\PublicKeyCredentialRpEntity;
use Webauthn\PublicKeyCredentialUserEntity;

final class Passkeys
{
    private SerializerInterface $serializer;

    public function __construct(private readonly EntityManagerInterface $em)
    {
        $manager = new AttestationStatementSupportManager([new NoneAttestationStatementSupport()]);
        $this->serializer = (new WebauthnSerializerFactory($manager))->create();
    }

    /** @return list<AdminPasskey> */
    public function registered(AdminUser $admin): array
    {
        return $this->em->getRepository(AdminPasskey::class)->findBy(['admin' => $admin]);
    }

    public function options(Request $request, ?AdminUser $admin): string
    {
        $host = $request->getHost();
        $challenge = random_bytes(32);
        if (null === $admin) {
            $options = new PublicKeyCredentialRequestOptions(
                $challenge, $host, userVerification: 'required', timeout: 90000,
            );
        } else {
            $exclude = [];
            $handle = random_bytes(32);
            foreach ($this->registered($admin) as $key) {
                if ($key->host === $host) {
                    $record = $this->serializer->deserialize($key->record, CredentialRecord::class, 'json');
                    $handle = $record->userHandle;
                    $exclude[] = $record->getPublicKeyCredentialDescriptor();
                }
            }
            $options = new PublicKeyCredentialCreationOptions(
                new PublicKeyCredentialRpEntity(id: $host),
                new PublicKeyCredentialUserEntity($admin->getEmail(), $handle, $admin->getEmail()),
                $challenge,
                [PublicKeyCredentialParameters::createPk(-7), PublicKeyCredentialParameters::createPk(-257)],
                new AuthenticatorSelectionCriteria(userVerification: 'required', residentKey: 'required'),
                'none', $exclude, 90000,
            );
        }
        $json = $this->serializer->serialize($options, 'json');
        $request->getSession()->set('webauthn', [
            'options' => $json, 'expires' => time() + 120,
            'origin' => $request->getSchemeAndHttpHost(), 'admin' => $admin?->getId(),
        ]);

        return $json;
    }

    private function consume(Request $request, ?AdminUser $admin): string
    {
        $data = $request->getSession()->remove('webauthn');
        if (!is_array($data) || !is_string($data['options'] ?? null)
            || !is_int($data['expires'] ?? null) || $data['expires'] < time()
            || ($data['origin'] ?? null) !== $request->getSchemeAndHttpHost()
            || ($data['admin'] ?? null) !== $admin?->getId()) {
            throw new \UnexpectedValueException('Ungültige Passkey-Anfrage.');
        }

        return $data['options'];
    }

    private function ceremonies(Request $request): CeremonyStepManagerFactory
    {
        $factory = new CeremonyStepManagerFactory();
        $factory->setAllowedOrigins([$request->getSchemeAndHttpHost()]);

        return $factory;
    }

    private function credential(Request $request): PublicKeyCredential
    {
        $json = $request->request->getString('credential');
        if ('' === $json || strlen($json) > 65536) {
            throw new \UnexpectedValueException();
        }

        return $this->serializer->deserialize($json, PublicKeyCredential::class, 'json');
    }

    public function register(Request $request, AdminUser $admin): void
    {
        $options = $this->serializer->deserialize($this->consume($request, $admin), PublicKeyCredentialCreationOptions::class, 'json');
        $credential = $this->credential($request);
        if (!$credential->response instanceof AuthenticatorAttestationResponse) {
            throw new \UnexpectedValueException();
        }

        $validator = new AuthenticatorAttestationResponseValidator($this->ceremonies($request)->creationCeremony());
        $record = $validator->check($credential->response, $options, $request->getHost());
        $id = hash('sha256', $record->publicKeyCredentialId);
        if ($credential->rawId !== $record->publicKeyCredentialId || null !== $this->em->find(AdminPasskey::class, $id)) {
            throw new \UnexpectedValueException();
        }

        $key = new AdminPasskey($id, $admin, $request->getHost(), $this->serializer->serialize($record, 'json'));
        $key->label = mb_substr(trim($request->request->getString('label')), 0, 60);
        $this->em->persist($key);
    }

    public function authenticate(Request $request): AdminUser
    {
        $options = $this->serializer->deserialize($this->consume($request, null), PublicKeyCredentialRequestOptions::class, 'json');
        $credential = $this->credential($request);
        $key = $this->em->find(AdminPasskey::class, hash('sha256', $credential->rawId));
        if (!$credential->response instanceof AuthenticatorAssertionResponse || null === $key
            || LoginMethod::Password === $key->admin->getLoginMethod() || $key->host !== $request->getHost()) {
            throw new \UnexpectedValueException();
        }

        $record = $this->serializer->deserialize($key->record, CredentialRecord::class, 'json');
        $validator = new AuthenticatorAssertionResponseValidator($this->ceremonies($request)->requestCeremony());
        $updated = $validator->check($record, $credential->response, $options, $request->getHost(), null);
        $key->lastUsed = time();
        $key->record = $this->serializer->serialize($updated, 'json');
        $this->em->flush();

        return $key->admin;
    }
}
