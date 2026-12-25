<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Command\RecoverAdminCommand;
use App\Enum\LoginMethod;
use App\Security\RecoveryCodes;
use Symfony\Component\Console\Tester\CommandTester;
use App\Entity\AdminPasskey;
use App\Entity\AdminUser;
use App\Security\AdminTotp;
use OTPHP\TOTP;
use Symfony\Component\Clock\NativeClock;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final class SecurityControllerTest extends WebTestCase
{
    /** @return array{KernelBrowser, AdminUser, array{_username:string, _password:string}} */
    private function prepareLogin(): array
    {
        $client = static::createClient();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $schema = new SchemaTool($em);
        $metadata = $em->getMetadataFactory()->getAllMetadata();
        $schema->dropSchema($metadata);
        $schema->createSchema($metadata);

        $credentials = ['_username' => 'admin@example.test', '_password' => 'test-only-password'];
        $admin = (new AdminUser())->setEmail($credentials['_username']);
        $hasher = static::getContainer()->get(UserPasswordHasherInterface::class);
        $admin->setPasswordHash($hasher->hashPassword($admin, $credentials['_password']));
        $em->persist($admin);
        $em->flush();

        return [$client, $admin, $credentials];
    }

    public function testSessionLoginAndLogoutRequireCsrfTokens(): void
    {
        [$client, , $credentials] = $this->prepareLogin();
        $client->request('POST', '/login', $credentials);
        self::assertResponseRedirects('http://localhost/login');
        $client->request('GET', '/login');
        $client->submitForm('Anmelden', $credentials);
        self::assertResponseRedirects('http://localhost/admin');

        $client->request('GET', '/logout');
        self::assertResponseStatusCodeSame(405);
        $client->request('POST', '/logout');
        self::assertResponseStatusCodeSame(403);
        $client->request('GET', '/admin/history');
        self::assertResponseIsSuccessful();
        $client->submitForm('Logout');
        self::assertResponseRedirects('http://localhost/login');
        $client->request('GET', '/admin/history');
        self::assertResponseRedirects('http://localhost/login');
    }

    public function testOptionalTotpRequiresConfirmationAndRejectsReuse(): void
    {
        [$client, $admin, $credentials] = $this->prepareLogin();
        $client->loginUser($admin);
        $client->request('GET', '/admin/security');
        $client->submitForm('Authenticator einrichten');
        $page = $client->followRedirect();
        $secret = $page->filter('#totp-secret')->text();
        self::assertNotSame('', $secret);
        self::assertStringContainsString('no-store', (string) $client->getResponse()->headers->get('Cache-Control'));
        $otp = TOTP::createFromSecret($secret, new NativeClock());
        $form = ['password' => $credentials['_password'], '_otp' => $otp->now()];
        $client->submitForm('Authenticator aktivieren', $form);
        $client->followRedirect();
        self::assertSelectorNotExists('#totp-secret');
        self::assertSelectorTextContains('.flash', 'aktiviert');
        $stored = static::getContainer()->get(EntityManagerInterface::class)->find(AdminUser::class, $admin->getId());
        self::assertInstanceOf(AdminUser::class, $stored);
        self::assertNotNull($stored->getTotpSecret());
        self::assertNotSame($secret, $stored->getTotpSecret());
        self::assertFalse(static::getContainer()->get(AdminTotp::class)->verify($stored, $form['_otp']));
        $client->submitForm('Logout');
        $client->request('GET', '/login');
        self::assertSelectorNotExists('input[name="_otp"]');
        $client->submitForm('Anmelden', $credentials);
        self::assertResponseRedirects('/login/code');
        $client->followRedirect();
        self::assertSelectorExists('input[autocomplete="one-time-code"]');
        self::assertSelectorNotExists('.topnav');
        $client->submitForm('Bestätigen', ['_auth_code' => $form['_otp']]);
        self::assertResponseRedirects('http://localhost/login/code');
        $client->request('GET', '/admin/security');
        self::assertResponseRedirects('http://localhost/login/code');
        $client->followRedirect();
        $client->submitForm('Anmeldung abbrechen');
        self::assertResponseRedirects('http://localhost/login');
    }

    public function testPasskeyOnlyRequiresAKeyForTheCurrentHost(): void
    {
        [$client, $admin, $credentials] = $this->prepareLogin();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $em->persist(new AdminPasskey(str_repeat('b', 64), $admin, 'other.example.test', '{}'));
        $em->flush();
        $client->loginUser($admin);
        $page = $client->request('GET', '/admin/security');
        self::assertSelectorExists('option[value="passkey"][disabled]');
        $client->request('POST', '/admin/security', [
            'action' => 'login_method', 'method' => 'passkey', 'password' => $credentials['_password'],
            '_csrf_token' => $page->filter('[data-passkey] input[name="_csrf_token"]')->attr('value'),
        ]);
        $client->followRedirect();
        self::assertSelectorTextContains('.flash', 'Passkey auf dieser Domain');
        self::assertSelectorExists('option[value="both"][selected]');
    }

    public function testPasskeyOnlyProtectsLastKeyAndRejectsPasswordLogin(): void
    {
        [$client, $admin, $credentials] = $this->prepareLogin();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $key = new AdminPasskey(str_repeat('a', 64), $admin, 'localhost', '{}');
        $em->persist($key);
        $em->flush();
        $client->loginUser($admin);
        $client->request('GET', '/admin/security');
        $client->submitForm('Anmeldemethode speichern', ['method' => 'passkey', 'password' => $credentials['_password']]);
        $page = $client->followRedirect();
        self::assertSelectorExists('option[value="passkey"][selected]');
        self::assertSelectorNotExists('button[value="remove"]');
        $client->request('POST', '/admin/security', [
            'action' => 'remove', 'id' => $key->id, 'password' => $credentials['_password'],
            '_csrf_token' => $page->filter('[data-passkey] input[name="_csrf_token"]')->attr('value'),
        ]);
        $client->followRedirect();
        self::assertSelectorTextContains('.flash', 'Aktiviere zuerst die Passwortanmeldung');
        $client->submitForm('Logout');
        $page = $client->followRedirect();
        self::assertSelectorNotExists('#password');
        $credentials['_csrf_token'] = $page->filter('[data-passkey] input[name="_csrf_token"]')->attr('value');
        $client->request('POST', '/login', $credentials);
        self::assertResponseRedirects('http://localhost/login');
        $client->request('GET', '/admin');
        self::assertResponseRedirects('http://localhost/login');
    }

    public function testPasskeySetupIsRestrictedAndRequiresCsrf(): void
    {
        [$client, $admin] = $this->prepareLogin();
        $client->request('GET', '/admin/security');
        self::assertResponseRedirects('http://localhost/login');
        $client->loginUser($admin);
        $client->request('POST', '/admin/security/passkey/options');
        self::assertResponseStatusCodeSame(403);
        $page = $client->request('GET', '/admin/security');
        $token = $page->filter('[data-passkey] input[name="_csrf_token"]')->attr('value');
        $client->request('POST', '/admin/security/passkey/options', ['_csrf_token' => $token]);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('"userVerification":"required"', (string) $client->getResponse()->getContent());
    }

    public function testPrintedCodesAreSingleViewHashedAndRevocable(): void
    {
        [$client, $admin, $credentials] = $this->prepareLogin();
        $client->loginUser($admin);
        $client->request('GET', '/admin/security');
        $page = $client->submitForm('Zehn neue Codes erstellen', ['password' => $credentials['_password']]);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('no-store', (string) $client->getResponse()->headers->get('Cache-Control'));
        $printed = $page->filter('.recovery-sheet code')->each(static fn ($node) => $node->text());
        self::assertCount(10, array_unique($printed));
        $db = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
        $stored = $db->fetchFirstColumn('SELECT digest FROM recovery_code');
        self::assertCount(10, $stored);
        self::assertNotContains(str_replace('-', '', $printed[0]), $stored);
        self::assertSame(1, (int) $db->fetchOne('SELECT COUNT(*) FROM security_event WHERE notify = 1'));
        $client->request('GET', '/admin/security');
        self::assertSelectorTextContains('body', '10 von 10');
        self::assertStringNotContainsString($printed[0], (string) $client->getResponse()->getContent());
        $client->submitForm('Zehn neue Codes erstellen', ['password' => $credentials['_password']]);
        $codes = static::getContainer()->get(RecoveryCodes::class);
        self::assertFalse($codes->consume(static::getContainer()->get(EntityManagerInterface::class)->find(AdminUser::class, $admin->getId()), $printed[0]));
    }

    public function testPasswordRecoveryNeverGrantsAdminAccessOrEnablesPasswordLogin(): void
    {
        [$client, $admin, $credentials] = $this->prepareLogin();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $admin->setLoginMethod(LoginMethod::Passkey);
        $em->persist(new AdminPasskey(str_repeat('b', 64), $admin, 'localhost', '{}'));
        $em->flush();
        $code = static::getContainer()->get(RecoveryCodes::class)->replace($admin)[0];
        $form = ['email' => $credentials['_username'], 'password' => $credentials['_password'], 'code' => $code];
        $client->request('POST', '/login/recovery', $form);
        self::assertResponseRedirects('http://localhost/login');
        $client->request('GET', '/login/recovery');
        $client->submitForm('Mit Passwort wiederherstellen', ['password' => 'wrong'] + $form);
        self::assertResponseRedirects('/login/recovery');
        $client->followRedirect();
        $client->submitForm('Mit Passwort wiederherstellen', $form);
        self::assertResponseRedirects('/login/recovery/setup');
        $client->followRedirect();
        self::assertSelectorExists('[name="confirm_keys"]');
        self::assertSelectorNotExists('.topnav');
        $client->request('GET', '/admin/security');
        self::assertResponseRedirects('http://localhost/login');
        $client->request('GET', '/login/recovery/setup');
        $client->submitForm('Abbrechen');
        $client->request('GET', '/login/recovery/setup');
        self::assertResponseRedirects('/login');
        $client->request('GET', '/login/recovery');
        $client->submitForm('Mit Passwort wiederherstellen', $form);
        self::assertResponseRedirects('/login/recovery');
        $client->request('GET', '/login');
        self::assertSelectorNotExists('#password');
        self::assertSame(9, static::getContainer()->get(RecoveryCodes::class)->remaining($admin));
    }

    public function testRecoverAppRequiresNewValidCodeAndEndsGrant(): void
    {
        [$client, $admin, $credentials] = $this->prepareLogin();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $admin->configureTotp('lost-device', 1);
        $em->flush();
        $code = static::getContainer()->get(RecoveryCodes::class)->replace($admin)[0];
        $client->request('GET', '/login/recovery');
        $client->submitForm('Mit Passwort wiederherstellen', [
            'email' => $credentials['_username'], 'password' => $credentials['_password'], 'code' => $code,
        ]);
        $page = $client->followRedirect();
        $secret = $page->filter('#totp-secret')->text();
        $client->submitForm('Neue App bestätigen', ['_otp' => 'invalid']);
        self::assertResponseRedirects('/login/recovery/setup');
        $client->followRedirect();
        self::assertSelectorTextContains('#totp-secret', $secret);
        $client->submitForm('Neue App bestätigen', ['_otp' => TOTP::createFromSecret($secret, new NativeClock())->now()]);
        self::assertResponseRedirects('/login');
        $client->request('GET', '/login/recovery/setup');
        self::assertResponseRedirects('/login');
        $client->request('GET', '/login');
        $client->submitForm('Anmelden', $credentials);
        self::assertResponseRedirects('/login/code');
    }

    public function testIdleAndRevokedSessionsAreRejected(): void
    {
        [$client, $admin] = $this->prepareLogin();
        foreach (['UPDATE admin_session SET last_seen = last_seen - 1800', 'DELETE FROM admin_session'] as $sql) {
            $client->loginUser($admin);
            $client->request('GET', '/admin/security');
            self::assertSelectorTextContains('.session-row', 'Diese Sitzung');
            static::getContainer()->get(EntityManagerInterface::class)->getConnection()->executeStatement($sql);
            $client->request('GET', '/admin/security');
            self::assertResponseRedirects('http://localhost/login');
        }
    }

    public function testRecoveryAttemptsAreLimited(): void
    {
        [$client] = $this->prepareLogin();
        $client->setServerParameter('REMOTE_ADDR', '192.0.2.86');
        for ($i = 0; $i < 6; ++$i) {
            $client->request('GET', '/login/recovery');
            $client->submitForm('Mit Passwort wiederherstellen', [
                'email' => 'unknown@example.test', 'password' => 'wrong', 'code' => 'invalid',
            ]);
            self::assertResponseStatusCodeSame(5 === $i ? 429 : 302);
        }
    }

    public function testEmergencyCommandRevokesPriorCodesAndExpires(): void
    {
        [, $admin] = $this->prepareLogin();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $admin->setLoginMethod(LoginMethod::Passkey);
        $em->flush();
        $codes = static::getContainer()->get(RecoveryCodes::class);
        $old = $codes->replace($admin)[0];
        $tester = new CommandTester(static::getContainer()->get(RecoverAdminCommand::class));
        $arguments = ['email' => $admin->getEmail()];
        self::assertSame(1, $tester->execute($arguments, ['interactive' => false]));
        self::assertSame(10, $codes->remaining($admin));
        $tester->setInputs(['yes', 'new-test-password', 'new-test-password']);
        self::assertSame(0, $tester->execute($arguments));
        self::assertSame(LoginMethod::Passkey, $admin->getLoginMethod());
        self::assertSame(0, $codes->remaining($admin));
        self::assertFalse($codes->consume($admin, $old));
        self::assertSame(1, preg_match('/[A-F0-9]{4}(?:-[A-F0-9]{4}){7}/', $tester->getDisplay(), $match));
        $em->getConnection()->executeStatement('UPDATE recovery_code SET expires = 1');
        self::assertFalse($codes->consume($admin, $match[0]));
    }
}
