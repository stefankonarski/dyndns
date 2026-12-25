<?php

declare(strict_types=1);

namespace App\Command;

use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\Question;
use Symfony\Component\Console\Style\SymfonyStyle;

final class AdminCredentialInput
{
    /**
     * @return array{email: string, password: string}|null
     */
    public static function parseAndValidate(InputInterface $input, OutputInterface $output): ?array
    {
        $email = $input->getArgument('email');
        $email = is_string($email) ? mb_strtolower(trim($email)) : '';
        $password = $input->getArgument('password');

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $output->writeln('<error>Ungültige E-Mail-Adresse.</error>');

            return null;
        }

        if (null === $password && $input->isInteractive()) {
            $question = (new Question('Admin-Passwort'))
                ->setHidden(true)
                ->setHiddenFallback(false)
                ->setTrimmable(false);
            $password = (new SymfonyStyle($input, $output))->askQuestion($question);
        }

        if (!is_string($password) || mb_strlen($password) < 12) {
            $output->writeln('<error>Passwort muss mindestens 12 Zeichen lang sein.</error>');

            return null;
        }

        return [
            'email' => $email,
            'password' => $password,
        ];
    }
}
