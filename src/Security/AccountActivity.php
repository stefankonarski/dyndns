<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\AdminUser;
use Doctrine\DBAL\Connection;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;

final readonly class AccountActivity
{
    private const IDLE_SECONDS = 1800;
    private const SESSION_KEY = 'admin_session';

    public function __construct(private Connection $db, private RequestStack $requests)
    {
    }

    // Serialize concurrent writes before changing any credentials or revoking sessions.
    public function guardVersion(AdminUser $admin, int $version): void
    {
        if (1 !== $this->db->executeStatement(
            'UPDATE admin_user SET security_version = security_version WHERE id = ? AND security_version = ?',
            [$admin->getId(), $version]
        )) {
            throw new ConflictHttpException('Sicherheitseinstellungen geändert. Bitte neu anmelden.');
        }
    }

    public function log(?AdminUser $admin, string $message, bool $notify = false): void
    {
        $this->db->insert('security_event', [
            'admin_id' => $admin?->getId(),
            'ip' => $this->requests->getCurrentRequest()?->getClientIp() ?? 'Konsole',
            'created' => time(), 'message' => $message, 'notify' => (int) $notify,
        ]);
        $this->db->executeStatement('DELETE FROM security_event WHERE created < ? AND notify = 0', [time() - 90 * 86400]);
    }

    public function start(AdminUser $admin, TokenInterface $token): void
    {
        $request = $this->requests->getCurrentRequest();
        $id = bin2hex(random_bytes(16));
        $token->setAttribute(self::SESSION_KEY, $id);
        $this->db->executeStatement('DELETE FROM admin_session WHERE last_seen <= ?', [time() - self::IDLE_SECONDS]);
        $this->db->insert('admin_session', [
            'id' => $id, 'admin_id' => $admin->getId(), 'last_seen' => time(),
            'ip' => $request?->getClientIp() ?? '-',
            'browser' => mb_substr(mb_scrub($request?->headers->get('User-Agent') ?? '-'), 0, 180),
        ]);
    }

    public function current(?TokenInterface $token): ?string
    {
        $id = $token?->hasAttribute(self::SESSION_KEY) ? $token->getAttribute(self::SESSION_KEY) : null;

        return is_string($id) ? $id : null;
    }

    public function refresh(AdminUser $admin, TokenInterface $token): bool
    {
        $id = $this->current($token);
        if (null === $id) {
            // Adopt valid sessions created before the registry was introduced.
            $this->start($admin, $token);

            return true;
        }

        return 1 === $this->db->executeStatement(
            'UPDATE admin_session SET last_seen = ? WHERE id = ? AND admin_id = ? AND last_seen > ?',
            [time(), $id, $admin->getId(), time() - self::IDLE_SECONDS]
        );
    }

    public function end(AdminUser $admin, string $id): bool
    {
        return 1 === $this->db->delete('admin_session', ['admin_id' => $admin->getId(), 'id' => $id]);
    }

    public function endOthers(AdminUser $admin, ?string $keep = null): void
    {
        $this->db->executeStatement('DELETE FROM admin_session WHERE admin_id = ? AND id != ?', [$admin->getId(), $keep ?? '']);
    }

    /** @return list<array<string,mixed>> */
    public function sessions(AdminUser $admin): array
    {
        return $this->db->fetchAllAssociative('SELECT * FROM admin_session WHERE admin_id = ? AND last_seen > ? ORDER BY last_seen DESC',
            [$admin->getId(), time() - self::IDLE_SECONDS]);
    }

    /** @return list<array<string,mixed>> */
    public function history(AdminUser $admin): array
    {
        return $this->db->fetchAllAssociative('SELECT created, message, ip FROM security_event WHERE admin_id = ? OR admin_id IS NULL ORDER BY id DESC LIMIT 50',
            [$admin->getId()]);
    }
}
