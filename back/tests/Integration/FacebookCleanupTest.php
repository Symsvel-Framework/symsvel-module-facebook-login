<?php

declare(strict_types=1);

namespace SymSvel\Module\FacebookLogin\Tests\Integration;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Translation\Loader\ArrayLoader;
use Symfony\Component\Translation\Translator;
use SymSvel\Module\FacebookLogin\Authorization\FacebookAttemptStore;
use SymSvel\Module\FacebookLogin\Callback\FacebookCallbackReceipts;
use SymSvel\Module\FacebookLogin\Callback\FacebookRevocationFence;
use SymSvel\Module\FacebookLogin\Command\CleanupFacebookLoginCommand;
use SymSvel\Module\FacebookLogin\Maintenance\FacebookCleanup;

final class FacebookCleanupTest extends TestCase
{
    private FacebookTestDatabase $database;
    private Connection $db;
    private FacebookCleanup $cleanup;

    protected function setUp(): void
    {
        $this->database = new FacebookTestDatabase();
        $this->db = $this->database->connect();
        $this->database->migrate($this->db);
        $this->cleanup = new FacebookCleanup(new FacebookAttemptStore($this->db, str_repeat('s', 32)),
            new FacebookCallbackReceipts($this->db, str_repeat('s', 32)), new FacebookRevocationFence($this->db));
    }

    protected function tearDown(): void
    {
        $this->database->clean($this->db);
    }

    private function seed(int $now): void
    {
        foreach ([$now - 1, $now, $now + 3600] as $i => $expiry) {
            $digest = hash('sha256', 'fixture-'.$i);
            $this->db->insert('symsvel_facebook_login_attempts', [
                'state_hash' => $digest, 'proof_hash' => $digest, 'configuration_hash' => $digest,
                'quota_hash' => $digest, 'mode' => 'login', 'expires_at' => $expiry,
            ]);
            $this->db->insert('symsvel_facebook_login_receipts', [
                'event_hash' => $digest, 'code_hash' => $digest, 'expires_at' => $expiry,
            ]);
            $this->db->insert('symsvel_facebook_login_fences', [
                'subject_hash' => $digest, 'blocked_before' => $expiry - 301, 'expires_at' => $expiry,
            ]);
        }
        $this->db->insert('symsvel_facebook_login_identities', [
            'subject_hash' => hash('sha256', 'linked'), 'user_id' => 1, 'linked_at' => $now - 1000,
        ]);
    }

    private function assertRemaining(int $count): void
    {
        foreach (['attempts', 'receipts', 'fences'] as $table) {
            self::assertSame($count, (int) $this->db->fetchOne('SELECT COUNT(*) FROM symsvel_facebook_login_'.$table));
        }
        self::assertSame(1, (int) $this->db->fetchOne('SELECT COUNT(*) FROM symsvel_facebook_login_identities'));
    }

    public function testOneBoundedPassPerTableAndExactExpiry(): void
    {
        $now = new \DateTimeImmutable('@2000');
        $this->seed($now->getTimestamp());
        self::assertSame(['attempts' => 1, 'receipts' => 1, 'fences' => 1], $this->cleanup->run($now, 1));
        $this->assertRemaining(2);
        self::assertSame(['attempts' => 1, 'receipts' => 1, 'fences' => 1], $this->cleanup->run($now, 1));
        $this->assertRemaining(1);
        self::assertSame(['attempts' => 0, 'receipts' => 0, 'fences' => 0], $this->cleanup->run($now));
        $this->assertRemaining(1);
        foreach (['attempts', 'receipts', 'fences'] as $table) {
            self::assertSame(5600, (int) $this->db->fetchOne('SELECT expires_at FROM symsvel_facebook_login_'.$table));
        }
    }

    public function testNativeConsoleTranslationsAndInvalidBatchDoesNotMutate(): void
    {
        $this->seed(time() - 10);
        $translator = new Translator('en');
        $translator->addLoader('array', new ArrayLoader());
        $translator->setFallbackLocales(['en']);
        $root = dirname(__DIR__, 2).'/translations/';
        $en = require $root.'facebook_login.en.php';
        $fr = require $root.'facebook_login.fr.php';
        self::assertSame(array_keys($en), array_keys($fr));
        foreach (['en' => $en, 'fr' => $fr] as $locale => $messages) {
            foreach ($messages as $message) self::assertNotSame('', trim($message));
            $translator->addResource('array', $messages, $locale, 'facebook_login');
        }
        $tester = new CommandTester(new CleanupFacebookLoginCommand($this->cleanup, $translator));
        self::assertSame(Command::INVALID, $tester->execute(['--locale' => 'fr', '--batch-size' => '1001']));
        self::assertStringContainsString($fr['cleanup.invalid_batch'], $tester->getDisplay());
        $this->assertRemaining(3);
        self::assertSame(Command::SUCCESS, $tester->execute(['--locale' => 'fr-FR', '--batch-size' => '1']));
        self::assertStringContainsString('Tentatives expirées supprimées : 1 ; reçus : 1 ; barrières de révocation : 1.', $tester->getDisplay());
        self::assertStringContainsString($fr['cleanup.more'], $tester->getDisplay());
        $this->assertRemaining(2);
        self::assertSame(Command::SUCCESS, $tester->execute(['--locale' => 'de-DE', '--batch-size' => '1']));
        self::assertStringContainsString('Expired attempts removed: 1; receipts: 1; revocation fences: 1.', $tester->getDisplay());
        $this->assertRemaining(1);
        self::assertSame(Command::SUCCESS, $tester->execute([]));
        self::assertStringContainsString('Expired attempts removed: 0; receipts: 0; revocation fences: 0.', $tester->getDisplay());
        $this->assertRemaining(1);
        $translator->setLocale('fr');
        self::assertSame($fr['cleanup.description'], (new CleanupFacebookLoginCommand($this->cleanup, $translator))->getDescription());
        $translator->setLocale('en');
        self::assertSame($en['cleanup.description'], (new CleanupFacebookLoginCommand($this->cleanup, $translator))->getDescription());
    }
}
