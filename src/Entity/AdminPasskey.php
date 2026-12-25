<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Index(name: 'idx_passkey_admin', columns: ['admin_id'])]
class AdminPasskey
{
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    public readonly \DateTimeImmutable $createdAt;

    #[ORM\Column(length: 60, options: ['default' => ''])]
    public string $label = '';

    #[ORM\Column(nullable: true)]
    public ?int $lastUsed = null;

    public function __construct(
        #[ORM\Id, ORM\Column(length: 64)]
        public readonly string $id,
        #[ORM\ManyToOne(targetEntity: AdminUser::class)]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public readonly AdminUser $admin,
        #[ORM\Column]
        public readonly string $host,
        #[ORM\Column(type: Types::TEXT)]
        public string $record,
    ) {
        $this->createdAt = new \DateTimeImmutable();
    }
}
