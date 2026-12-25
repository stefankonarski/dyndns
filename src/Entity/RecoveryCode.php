<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
class RecoveryCode
{
    #[ORM\Id, ORM\Column]
    public int $adminId;

    #[ORM\Id, ORM\Column(length: 64)]
    public string $digest;

    #[ORM\Column(nullable: true)]
    public ?int $expires;
}
