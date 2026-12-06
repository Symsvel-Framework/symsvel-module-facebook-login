<?php

declare(strict_types=1);

namespace SymSvel\Module\FacebookLogin\Tests\Unit;

use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\TestCase;
use SymSvel\Module\FacebookLogin\Settings\FacebookLoginSettingProvider;
use SymSvel\Module\FacebookLogin\Settings\FacebookLoginSettings;
use SymSvel\Module\FacebookLogin\Settings\FacebookLoginSnapshot;
use SymSvel\Module\Settings\Entity\Setting;
use SymSvel\Module\Settings\Repository\SettingRepository;
use SymSvel\Module\Settings\Service\SettingKeyQualifier;
use SymSvel\Module\Settings\Service\SettingManager;
use SymSvel\Module\Settings\Service\SettingRegistry;
use SymSvel\Module\Settings\Service\SettingSecretCipher;

final class FacebookLoginSettingsTest extends TestCase
{
    private const ORIGIN = 'https://app.example.test';
    private const SECRET = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private function values(): array
    {
        return ['facebook-login.enabled' => '1', 'facebook-login.app_id' => '123', 'facebook-login.app_secret' => self::SECRET];
    }

    public function testNativeDefinitionsAreNonBlockingPrivateAndDisabledByDefault(): void
    {
        $definitions = iterator_to_array((new FacebookLoginSettingProvider())->definitions());
        self::assertCount(3, $definitions);
        self::assertSame('0', $definitions[0]->defaultValue);
        self::assertTrue($definitions[2]->secret);
        foreach ($definitions as $definition) {
            self::assertFalse($definition->public);
            self::assertFalse($definition->blocking);
        }
    }

    public function testSnapshotRejectsDisabledIncompleteInvalidAndUntrustedConfiguration(): void
    {
        $revision = str_repeat('a', 64);
        $values = $this->values();
        $snapshot = FacebookLoginSnapshot::fromSettings($values, self::ORIGIN, $revision);
        self::assertNotNull($snapshot);
        self::assertSame(self::ORIGIN.'/facebook-login/callback', $snapshot->configuration->redirectUri);
        self::assertNotSame($snapshot->fingerprint(), FacebookLoginSnapshot::fromSettings($values, self::ORIGIN, str_repeat('b', 64))?->fingerprint());
        self::assertNull(FacebookLoginSnapshot::fromSettings([], self::ORIGIN, $revision));
        self::assertNull(FacebookLoginSnapshot::fromSettings(array_replace($values, ['facebook-login.enabled' => '0']), self::ORIGIN, $revision));
        self::assertNull(FacebookLoginSnapshot::fromSettings(array_replace($values, ['facebook-login.app_secret' => 'bad']), self::ORIGIN, $revision));
        self::assertNull(FacebookLoginSnapshot::fromSettings($values, 'http://localhost:8080', $revision));
        self::assertNull(FacebookLoginSnapshot::fromSettings($values, self::ORIGIN, 'invalid'));
        self::assertNotSame($snapshot->fingerprint(), FacebookLoginSnapshot::fromSettings(array_replace($values, ['facebook-login.app_id' => '999']), self::ORIGIN, $revision)?->fingerprint());
    }

    public function testRealSettingsSnapshotDoesNotReviveAfterDisableAndRestore(): void
    {
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        try {
            $configuration = ORMSetup::createAttributeMetadataConfiguration(
                paths: [dirname((new \ReflectionClass(Setting::class))->getFileName())],
                isDevMode: true,
            );
            $configuration->enableNativeLazyObjects(true);
            $em = new EntityManager($db, $configuration);
            (new SchemaTool($em))->createSchema([$em->getClassMetadata(Setting::class)]);
            $doctrine = $this->createMock(ManagerRegistry::class);
            $doctrine->method('getManagerForClass')->willReturn($em);
            $registry = new SettingRegistry([]);
            $registry->registerOwned(new FacebookLoginSettingProvider(), 'facebook-login', new SettingKeyQualifier());
            $manager = new SettingManager($registry, new SettingRepository($doctrine), $em, new SettingSecretCipher('facebook-settings-fixture-secret'));
            $settings = new FacebookLoginSettings($manager, self::ORIGIN);
            self::assertNull($settings->current());
            foreach ($this->values() as $key => $value) {
                $manager->set($key, $value);
            }
            $manager->flush();
            $initial = $settings->current();
            self::assertNotNull($initial);
            $stored = $db->fetchOne('SELECT '.$db->quoteIdentifier('value').' FROM symsvel_settings WHERE setting_key = ?', ['facebook-login.app_secret']);
            self::assertIsString($stored);
            self::assertNotSame(self::SECRET, $stored);
            self::assertSame(self::SECRET, $initial->configuration->secret());
            $manager->set('facebook-login.enabled', '0');
            $manager->flush();
            self::assertNull($settings->current());
            $manager->set('facebook-login.enabled', '1');
            $manager->flush();
            $restored = $settings->current();
            self::assertNotNull($restored);
            self::assertNotSame($initial->fingerprint(), $restored->fingerprint());
            $db->transactional(function () use ($settings, $restored): void {
                self::assertSame($restored->fingerprint(), $settings->current(true)?->fingerprint());
            });
        } finally {
            $db->close();
        }
    }
}
