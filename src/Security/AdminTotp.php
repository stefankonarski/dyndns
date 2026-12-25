<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\AdminUser;
use Doctrine\DBAL\Connection;
use OTPHP\TOTP;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final readonly class AdminTotp
{
    public function __construct(
        private Connection $connection,
        private ClockInterface $clock,
        #[Autowire('%env(TOTP_KEY)%')] private string $key,
        #[Autowire('%kernel.secret%')] private string $appSecret,
    ) {
    }

    private function encryptionKey(AdminUser $admin): string
    {
        $key = '' === $this->key ? $this->appSecret : $this->key;
        if ('' === $key) {
            throw new \LogicException('TOTP encryption key missing.');
        }

        return hash_hkdf('sha256', $key, SODIUM_CRYPTO_SECRETBOX_KEYBYTES, 'dyndns/totp/'.$admin->getId());
    }

    public function generate(): string
    {
        return TOTP::generate($this->clock, 20)->getSecret();
    }

    public function provisioningUri(AdminUser $admin, string $secret): string
    {
        if ('' === $secret) {
            throw new \InvalidArgumentException('Empty TOTP secret.');
        }

        return TOTP::createFromSecret($secret, $this->clock)
            ->withLabel($admin->getUserIdentifier())->withIssuer('DynDNS')->getProvisioningUri();
    }

    public function activate(AdminUser $admin, string $secret, string $code): bool
    {
        return null === $admin->getTotpSecret() && $this->replace($admin, $secret, $code);
    }

    public function replace(AdminUser $admin, string $secret, string $code): bool
    {
        $step = $this->validStep($secret, $code);
        if (null === $step) {
            return false;
        }
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $admin->configureTotp(base64_encode($nonce.sodium_crypto_secretbox($secret, $nonce, $this->encryptionKey($admin))), $step);

        return true;
    }

    public function verify(AdminUser $admin, string $code): bool
    {
        $stored = $admin->getTotpSecret();
        if (null === $stored) {
            return true;
        }

        $bytes = base64_decode($stored, true);
        $size = SODIUM_CRYPTO_SECRETBOX_NONCEBYTES;
        if (false === $bytes || strlen($bytes) <= $size + SODIUM_CRYPTO_SECRETBOX_MACBYTES) {
            return false;
        }
        $secret = sodium_crypto_secretbox_open(substr($bytes, $size), substr($bytes, 0, $size), $this->encryptionKey($admin));
        if (false === $secret || null === ($step = $this->validStep($secret, $code))) {
            return false;
        }

        // Claim this time step once, even across concurrent login requests.
        return 1 === $this->connection->executeStatement(
            'UPDATE admin_user SET totp_step = ? WHERE id = ? AND totp_secret = ? AND (totp_step IS NULL OR totp_step < ?)',
            [$step, $admin->getId(), $stored, $step]
        );
    }

    private function validStep(string $secret, string $code): ?int
    {
        if ('' === $secret || !preg_match('/^[0-9]{6}$/D', $code)) {
            return null;
        }
        $otp = TOTP::createFromSecret($secret, $this->clock);
        $now = $this->clock->now()->getTimestamp();
        foreach ([$now, $now - 30] as $timestamp) {
            if ($timestamp > 0 && $otp->verify($code, $timestamp)) {
                return intdiv($timestamp, 30);
            }
        }

        return null;
    }
}
