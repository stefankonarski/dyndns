<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\AdminUser;
use Doctrine\DBAL\Connection;

final readonly class RecoveryCodes
{
    public function __construct(private Connection $db)
    {
    }

    public function remaining(AdminUser $admin): int
    {
        $count = $this->db->fetchOne('SELECT COUNT(*) FROM recovery_code WHERE admin_id = ? AND expires IS NULL', [$admin->getId()]);

        return is_numeric($count) ? (int) $count : 0;
    }

    /** @return list<string> */
    public function replace(AdminUser $admin, bool $emergency = false): array
    {
        return $this->db->transactional(function () use ($admin, $emergency): array {
            $this->db->delete('recovery_code', ['admin_id' => $admin->getId()]);
            $codes = [];
            for ($i = 0; $i < ($emergency ? 1 : 10); ++$i) {
                $code = strtoupper(bin2hex(random_bytes(16)));
                $this->db->insert('recovery_code', ['admin_id' => $admin->getId(), 'digest' => hash('sha256', $code), 'expires' => $emergency ? time() + 900 : null]);
                $codes[] = implode('-', str_split($code, 4));
            }

            return $codes;
        });
    }

    public function consume(AdminUser $admin, #[\SensitiveParameter] string $input): bool
    {
        $code = strtoupper(str_replace([' ', '-'], '', trim($input)));

        return 1 === $this->db->executeStatement(
            'DELETE FROM recovery_code WHERE admin_id = ? AND digest = ? AND (expires IS NULL OR expires > ?) AND EXISTS
             (SELECT 1 FROM admin_user WHERE id = ? AND security_version = ?)',
            [$admin->getId(), hash('sha256', $code), time(), $admin->getId(), $admin->getSecurityVersion()]
        );
    }
}
