<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\AdminPasskey;
use App\Entity\AdminUser;
use App\Enum\LoginMethod;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<AdminUser>
 */
class AdminUserRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, AdminUser::class);
    }

    public function offersPassword(): bool
    {
        return $this->count(['loginMethod' => [LoginMethod::Both, LoginMethod::Password]]) > 0 || 0 === $this->count([]);
    }

    public function offersPasskey(string $host): bool
    {
        return null !== $this->createQueryBuilder('admin')
            ->select('admin.id')
            ->innerJoin(AdminPasskey::class, 'pk', 'WITH', 'pk.admin = admin')
            ->where('pk.host = :host AND admin.loginMethod != :password')
            ->setParameter('host', $host)
            ->setParameter('password', LoginMethod::Password)
            ->setMaxResults(1)
            ->getQuery()->getOneOrNullResult();
    }
}
