<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Index(name: 'idx_session_admin', columns: ['admin_id'])]
class AdminSession
{
    #[ORM\Id, ORM\Column(length: 32)]
    public string $id;

    #[ORM\Column]
    public int $adminId;

    #[ORM\Column(length: 64)]
    public string $ip;

    #[ORM\Column(length: 180)]
    public string $browser;

    #[ORM\Column]
    public int $lastSeen;
}
