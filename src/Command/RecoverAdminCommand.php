<?php

declare(strict_types=1);

namespace App\Command;

use App\Enum\LoginMethod;
use App\Repository\AdminUserRepository;
use App\Security\AccountActivity;
use App\Security\Passkeys;
use App\Security\RecoveryCodes;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\Question;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

#[AsCommand(name: 'app:recover-admin', description: 'Interaktive Notfall-Wiederherstellung eines Admin-Kontos.')]
final class RecoverAdminCommand extends Command
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly AdminUserRepository $admins,
        private readonly UserPasswordHasherInterface $hasher,
        private readonly RecoveryCodes $codes,
        private readonly AccountActivity $activity,
        private readonly Passkeys $keys,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('email', InputArgument::REQUIRED, 'Admin-E-Mail');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $email = $input->getArgument('email');
        if (!$input->isInteractive() || !is_string($email)
            || null === ($admin = $this->admins->findOneBy(['email' => mb_strtolower(trim($email))]))) {
            $io->error('Interaktive Konsole und bestehendes Konto erforderlich.');

            return self::FAILURE;
        }
        if (null === $admin->getTotpSecret() && (LoginMethod::Password === $admin->getLoginMethod()
            || (LoginMethod::Both === $admin->getLoginMethod() && [] === $this->keys->registered($admin)))) {
            $io->error('Für dieses Konto genügt app:change-admin-password.');

            return self::FAILURE;
        }
        if (!$io->confirm('Passwort ersetzen, alle Sitzungen beenden und alle bisherigen Wiederherstellungscodes widerrufen?', false)) {
            return self::FAILURE;
        }
        $ask = static fn (string $prompt): mixed => $io->askQuestion((new Question($prompt))
            ->setHidden(true)->setHiddenFallback(false)->setTrimmable(false));
        $password = $ask('Neues Passwort (mindestens 15 Zeichen)');
        if (!is_string($password) || mb_strlen($password) < 15 || $password !== $ask('Passwort wiederholen')) {
            $io->error('Passwort zu kurz oder Eingaben verschieden.');

            return self::FAILURE;
        }

        $admin->setPasswordHash($this->hasher->hashPassword($admin, $password));
        $code = $this->em->wrapInTransaction(function () use ($admin): string {
            $this->activity->guardVersion($admin, $admin->getSecurityVersion());
            $admin->invalidateOtherSessions();
            $this->activity->endOthers($admin);
            $this->activity->log($admin, 'Notfall-Wiederherstellung über Konsole gestartet, Passwort ersetzt', true);

            return $this->codes->replace($admin, true)[0];
        });
        $io->writeln('Einmalcode für /login/recovery mit dem neuen Passwort (15 Minuten gültig)');
        $io->writeln($code);

        return self::SUCCESS;
    }
}
