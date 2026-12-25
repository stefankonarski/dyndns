<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Index(name: 'idx_event_created', columns: ['created'])]
class SecurityEvent
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public int $id;

    #[ORM\Column(nullable: true)]
    public ?int $adminId;

    #[ORM\Column(length: 64)]
    public string $ip;

    #[ORM\Column]
    public string $message;

    #[ORM\Column]
    public int $created;

    #[ORM\Column]
    public bool $notify;
}
