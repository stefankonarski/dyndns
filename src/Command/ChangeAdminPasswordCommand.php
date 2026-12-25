<?php

declare(strict_types=1);

namespace App\Command;

use App\Security\AccountActivity;
use App\Repository\AdminUserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

#[AsCommand(name: 'app:change-admin-password', description: 'Ändert das Passwort eines bestehenden Admin-Users.')]
class ChangeAdminPasswordCommand extends Command
{
    public function __construct(
        private readonly AccountActivity $activity,
        private readonly EntityManagerInterface $entityManager,
        private readonly UserPasswordHasherInterface $passwordHasher,
        private readonly AdminUserRepository $adminUserRepository,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('email', InputArgument::REQUIRED, 'Admin-E-Mail')
            ->addArgument('password', InputArgument::OPTIONAL, 'Neues Admin-Passwort (mindestens 12 Zeichen)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $credentials = AdminCredentialInput::parseAndValidate($input, $output);
        if (null === $credentials) {
            return Command::FAILURE;
        }

        $email = $credentials['email'];
        $password = $credentials['password'];

        $user = $this->adminUserRepository->findOneBy(['email' => $email]);
        if (null === $user) {
            $output->writeln('<error>Admin-User mit dieser E-Mail wurde nicht gefunden.</error>');

            return Command::FAILURE;
        }

        $user->setPasswordHash($this->passwordHasher->hashPassword($user, $password));
        $this->entityManager->wrapInTransaction(function () use ($user): void {
            $this->activity->guardVersion($user, $user->getSecurityVersion());
            $user->invalidateOtherSessions();
            $this->activity->endOthers($user);
            $this->activity->log($user, 'Admin-Passwort über Konsole geändert', true);
        });

        $output->writeln('<info>Admin-Passwort wurde aktualisiert.</info>');

        return Command::SUCCESS;
    }
}
