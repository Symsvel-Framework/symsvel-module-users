<?php

declare(strict_types=1);

namespace SymSvel\Module\Users\Tests\Unit;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\DBAL\DriverManager;
use SymSvel\Module\Auth\Identity\AppPasswordConfirmation;
use PHPUnit\Framework\TestCase;
use SymSvel\Module\Auth\Identity\PasswordPrincipal;
use SymSvel\Module\Auth\Identity\PrincipalStatus;
use SymSvel\Module\Auth\Token\TokenSubject;
use SymSvel\Module\Users\Auth\UserIdentityProvider;

final class UserIdentityProviderTest extends TestCase
{
    public function testImplementsAuthContracts(): void
    {
        self::assertTrue(is_subclass_of(UserIdentityProvider::class, PasswordPrincipal::class));
        self::assertTrue(is_subclass_of(UserIdentityProvider::class, PrincipalStatus::class));
        self::assertTrue(is_subclass_of(UserIdentityProvider::class, AppPasswordConfirmation::class));
    }

    public function testRejectsBoContextAndInvalidEmailWithoutDatabaseAccess(): void
    {
        $manager = $this->createMock(EntityManagerInterface::class);
        $manager->expects(self::never())->method('getRepository');
        $manager->expects(self::never())->method('find');
        $provider = new UserIdentityProvider($manager);

        self::assertNull($provider->authenticate('bo', 'user@example.test', 'secret'));
        self::assertNull($provider->authenticate('app', 'invalid', 'secret'));
        self::assertNull($provider->authenticate('app', str_repeat('x', 250).'@example.test', 'secret'));
        self::assertFalse($provider->isActive(new TokenSubject('bo', 1)));
    }

    public function testSensitiveActionChecksPersistedPasswordAndActiveAppIdentityUnderTransaction(): void
    {
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        try {
            $db->executeStatement('CREATE TABLE symsvel_users (id INTEGER PRIMARY KEY, password_hash VARCHAR(255) NOT NULL, enabled BOOLEAN NOT NULL, email_verified_at VARCHAR(32), anonymized_at VARCHAR(32))');
            $db->insert('symsvel_users', ['id' => 7, 'password_hash' => password_hash('original-password', PASSWORD_ARGON2ID),
                'enabled' => 1, 'email_verified_at' => '2026-11-29 12:00:00']);
            $em = $this->createMock(EntityManagerInterface::class);
            $em->method('getConnection')->willReturn($db);
            $em->expects(self::never())->method('getRepository');
            $em->expects(self::never())->method('find');
            $provider = new UserIdentityProvider($em);
            $subject = new TokenSubject('app', 7);
            self::assertFalse($provider->confirmAppPassword($subject, 'original-password'));
            $confirm = static fn (TokenSubject $who, string $password): bool =>
                $db->transactional(static fn (): bool => $provider->confirmAppPassword($who, $password));
            self::assertTrue($confirm($subject, 'original-password'));
            self::assertFalse($confirm(new TokenSubject('bo', 7), 'original-password'));
            self::assertFalse($confirm(new TokenSubject('app', 999), 'original-password'));
            self::assertFalse($confirm($subject, 'wrong'));
            self::assertFalse($confirm($subject, ''));
            self::assertFalse($confirm($subject, "bad\0password"));
            $db->update('symsvel_users', ['password_hash' => password_hash('new-password', PASSWORD_ARGON2ID)], ['id' => 7]);
            self::assertFalse($confirm($subject, 'original-password'));
            self::assertTrue($confirm($subject, 'new-password'));
            $db->update('symsvel_users', ['enabled' => 0], ['id' => 7]);
            self::assertFalse($confirm($subject, 'new-password'));
            $db->update('symsvel_users', ['enabled' => 1, 'email_verified_at' => null], ['id' => 7]);
            self::assertFalse($confirm($subject, 'new-password'));
            $db->update('symsvel_users', ['email_verified_at' => '2026-11-29 12:00:00', 'anonymized_at' => '2026-11-29 12:00:00'], ['id' => 7]);
            self::assertFalse($confirm($subject, 'new-password'));
        } finally {
            $db->close();
        }
    }
}
