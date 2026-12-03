<?php

declare(strict_types=1);

namespace SymSvel\Module\Users\Tests\Integration;

use Composer\InstalledVersions;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use DoctrineMigrations\Version20261202120000;
use DoctrineMigrations\Version20261202140000;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use SymSvel\Module\Documents\DocumentService;
use SymSvel\Module\Documents\DocumentVisibility;
use SymSvel\Module\Documents\Persistence\DocumentRepository;
use SymSvel\Module\Documents\Storage\LocalStorageOperator;
use SymSvel\Module\Documents\Storage\StorageSpace;
use SymSvel\Module\Documents\Storage\StorageUrlResolver;
use SymSvel\Module\Users\Service\UserAvatarStorage;
use SymSvel\Module\Users\Service\UserAvatarRelations;
use DoctrineMigrations\Version20261203160000;

final class UserAvatarStorageTest extends TestCase
{
    private Connection $db;
    private LocalStorageOperator $disk;
    private DocumentService $documents;
    private UserAvatarStorage $avatars;
    private UserAvatarRelations $relations;
    private string $root;

    protected function setUp(): void
    {
        $path = InstalledVersions::getInstallPath('symsvel-framework/module-documents');
        self::assertNotNull($path);
        require_once $path.'/Migration/Version20261202120000.php';
        require_once $path.'/Migration/Version20261202140000.php';
        $this->db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->db->executeStatement('PRAGMA foreign_keys = ON');
        $schema = new Schema();
        // Keep the existing account schema and data through the additive upgrade.
        $root = dirname(__DIR__, 3);
        foreach (['20200101000230', '20261115000002', '20261117000002', '20261127134501', '20261128101501'] as $version) {
            require_once $root.'/Migration/Version'.$version.'.php';
            $class = 'DoctrineMigrations\\Version'.$version;
            (new $class($this->db, new NullLogger()))->up($schema);
        }
        (new Version20261202120000($this->db, new NullLogger()))->up($schema);
        (new Version20261202140000($this->db, new NullLogger()))->up($schema);
        foreach ($schema->toSql($this->db->getDatabasePlatform()) as $sql) {
            $this->db->executeStatement($sql);
        }
        foreach ([12, 34] as $user) {
            $this->db->insert('symsvel_users', [
                'id' => $user, 'email' => $user.'@example.test', 'password_hash' => '!TEST!',
                'enabled' => true, 'created_at' => '2026-12-01 10:00:00',
            ]);
        }
        require_once $root.'/Migration/Version20261203160000.php';
        $manager = $this->db->createSchemaManager();
        $before = $manager->introspectSchema();
        $after = clone $before;
        (new Version20261203160000($this->db, new NullLogger()))->up($after);
        foreach ($this->db->getDatabasePlatform()->getAlterSchemaSQL($manager->createComparator()->compareSchemas($before, $after)) as $sql) {
            $this->db->executeStatement($sql);
        }

        $this->root = sys_get_temp_dir().'/symsvel-avatar-'.bin2hex(random_bytes(12));
        mkdir($this->root, 0700);
        $this->disk = new LocalStorageOperator($this->root);
        $this->documents = new DocumentService(
            new DocumentRepository($this->db),
            $this->disk,
            new StorageUrlResolver('', backendOrigin: 'https://api.example.test'),
        );
        $this->avatars = new UserAvatarStorage($this->documents);
        $this->relations = new UserAvatarRelations($this->db, $this->documents);
    }

    protected function tearDown(): void
    {
        if (isset($this->db)) {
            $this->db->close();
        }
        if (isset($this->root) && is_dir($this->root)) {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST,
            );
            foreach ($iterator as $entry) {
                $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
            }
            rmdir($this->root);
        }
    }

    public function testRealPrivateStorageKeepsOwnersAndOperationsSeparate(): void
    {
        $bytes = $this->png();
        $first = $this->avatars->upload(12, str_repeat('a', 32), $this->file($bytes, 'photo.jpg'));
        $second = $this->avatars->upload(34, str_repeat('b', 32), $this->file($bytes, 'photo.jpg'));
        $replacement = $this->avatars->upload(12, str_repeat('c', 32), $this->file($bytes, 'photo.jpg'));

        foreach ([$first, $second, $replacement] as $document) {
            self::assertSame(DocumentVisibility::PRIVATE, $document->visibility);
            self::assertSame('image/png', $document->mimeType);
            self::assertSame(hash('sha256', $bytes), $document->sha256);
            self::assertTrue($this->disk->exists(StorageSpace::PRIVATE, $document->storageKey));
            self::assertFalse($this->disk->exists(StorageSpace::PUBLIC, $document->storageKey));
            $stream = $this->documents->openRead($document->id);
            try {
                self::assertSame($bytes, stream_get_contents($stream));
            } finally {
                fclose($stream);
            }
        }
        self::assertSame('users/12/avatars/'.str_repeat('a', 32).'/'.$first->id.'.png', $first->storageKey);
        self::assertSame('users/34/avatars/'.str_repeat('b', 32).'/'.$second->id.'.png', $second->storageKey);
        self::assertSame('users/12/avatars/'.str_repeat('c', 32).'/'.$replacement->id.'.png', $replacement->storageKey);
        self::assertNotSame($first->id, $replacement->id);
        self::assertTrue($this->documents->delete($first->id));
        self::assertFalse($this->disk->exists(StorageSpace::PRIVATE, $first->storageKey));
        self::assertNotNull($this->documents->find($second->id));
        self::assertNotNull($this->documents->find($replacement->id));
    }

    public function testDisguisedTextAndOversizedImageNeverReserveDocuments(): void
    {
        foreach (['Not an image.', $this->png().str_repeat("\0", UserAvatarStorage::MAX_BYTES)] as $bytes) {
            try {
                $this->avatars->upload(12, str_repeat('a', 32), $this->file($bytes, 'photo.jpg'));
                self::fail('An invalid avatar must be refused.');
            } catch (\InvalidArgumentException $exception) {
                self::assertStringStartsWith('documents.upload.', $exception->getMessage());
            }
            self::assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM symsvel_documents'));
        }
    }

    public function testPolicyRejectsSvgAndInvalidOwnerOrOperation(): void
    {
        $policy = UserAvatarStorage::policy();
        self::assertSame(2097152, $policy->maxBytes);
        self::assertSame(['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'], $policy->allowedTypes);
        foreach ([[0, str_repeat('a', 32)], [12, '../other-user']] as [$owner, $operation]) {
            try {
                $this->avatars->upload($owner, $operation, $this->file($this->png(), 'photo.png'));
                self::fail('Invalid internal identity must be refused.');
            } catch (\InvalidArgumentException $exception) {
                self::assertSame('Invalid internal avatar operation.', $exception->getMessage());
            }
        }
        self::assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM symsvel_documents'));
    }

    public function testAdditiveUpgradeAndDurableReplacementAndRemoval(): void
    {
        self::assertSame('12@example.test', $this->db->fetchOne('SELECT email FROM symsvel_users WHERE id = 12'));
        self::assertNull($this->relations->current(12));

        $operation = $this->relations->beginUpload(12);
        $first = $this->avatars->upload(12, $operation, $this->file($this->png(), 'first.png'));
        self::assertNull($this->relations->attach(12, $operation, $first));
        self::assertSame($first->id, $this->relations->current(12)?->id);
        self::assertNull($this->relations->current(34));

        $otherOperation = $this->relations->beginUpload(34);
        $other = $this->avatars->upload(34, $otherOperation, $this->file($this->png(), 'other.png'));
        $this->relations->attach(34, $otherOperation, $other);

        $operation = $this->relations->beginUpload(12);
        $replacement = $this->avatars->upload(12, $operation, $this->file($this->png(), 'replacement.png'));
        self::assertSame($operation, $this->relations->attach(12, $operation, $replacement));
        self::assertSame($replacement->id, $this->relations->current(12)?->id);
        self::assertSame($first->id, $this->db->fetchOne('SELECT document_id FROM symsvel_user_avatar_operations WHERE id = ?', [$operation]));
        // A new service instance simulates the next request/process.
        $relations = new UserAvatarRelations($this->db, $this->documents);
        $relations->cleanup($operation);
        $relations->cleanup($operation);
        self::assertNull($this->documents->find($first->id));
        self::assertFalse($this->disk->exists(StorageSpace::PRIVATE, $first->storageKey));
        self::assertSame($other->id, $relations->current(34)?->id);

        $cleanup = $relations->detach(12);
        self::assertNotNull($cleanup);
        self::assertNull($relations->current(12));
        $relations->cleanup($cleanup);
        self::assertNull($this->documents->find($replacement->id));
        self::assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM symsvel_user_avatar_operations'));
        self::assertSame($other->id, $relations->current(34)?->id);
    }

    public function testRejectsCrossOwnerAndConcurrentCreationAndProtectsLiveDocuments(): void
    {
        $operation = $this->relations->beginUpload(12);
        $otherOperation = $this->relations->beginUpload(34);
        $other = $this->avatars->upload(34, $otherOperation, $this->file($this->png(), 'other.png'));
        try {
            $this->relations->attach(12, $operation, $other);
            self::fail('A foreign document must not be attached.');
        } catch (\DomainException) {
            self::assertNull($this->relations->current(12));
        }
        try {
            $this->relations->beginUpload(12);
            self::fail('Concurrent uploads for the same owner must be refused.');
        } catch (\DomainException) {
            self::assertSame(2, (int) $this->db->fetchOne('SELECT COUNT(*) FROM symsvel_user_avatar_operations'));
        }

        $this->relations->cancelUnstartedUpload(12, $operation);
        $this->relations->attach(34, $otherOperation, $other);
        try {
            $this->documents->delete($other->id);
            self::fail('A live business link must prevent physical deletion.');
        } catch (\SymSvel\Module\Documents\DocumentDeletionException $error) {
            self::assertInstanceOf(\Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException::class, $error->getPrevious());
            self::assertTrue($this->disk->exists(StorageSpace::PRIVATE, $other->storageKey));
            self::assertSame($other->id, $this->relations->current(34)?->id);
        }
    }

    public function testAccountTransactionRollbackAndCleanupIntentSurvivingDeletion(): void
    {
        $operation = $this->relations->beginUpload(12);
        $document = $this->avatars->upload(12, $operation, $this->file($this->png(), 'avatar.png'));
        $this->relations->attach(12, $operation, $document);
        $this->db->beginTransaction();
        $this->relations->detachInTransaction(12);
        $this->db->rollBack();
        self::assertSame($document->id, $this->relations->current(12)?->id);
        self::assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM symsvel_user_avatar_operations'));

        $this->db->beginTransaction();
        $cleanup = $this->relations->detachInTransaction(12);
        $this->db->delete('symsvel_users', ['id' => 12]);
        $this->db->commit();
        self::assertNotNull($cleanup);
        self::assertSame($document->id, $this->db->fetchOne('SELECT document_id FROM symsvel_user_avatar_operations WHERE id = ?', [$cleanup]));
        $this->relations->cleanup($cleanup);
        self::assertNull($this->documents->find($document->id));
        self::assertFalse($this->disk->exists(StorageSpace::PRIVATE, $document->storageKey));
    }

    public function testAmbiguousPhysicalDeletionKeepsBusinessAndDocumentsIntents(): void
    {
        $operation = $this->relations->beginUpload(12);
        $document = $this->avatars->upload(12, $operation, $this->file($this->png(), 'avatar.png'));
        $this->relations->attach(12, $operation, $document);
        $cleanup = $this->relations->detach(12);
        self::assertNotNull($cleanup);
        // Missing bytes must not be interpreted as a completed deletion.
        self::assertTrue($this->disk->delete(StorageSpace::PRIVATE, $document->storageKey));
        try {
            $this->relations->cleanup($cleanup);
            self::fail('Ambiguous deletion must retain evidence.');
        } catch (\SymSvel\Module\Documents\DocumentDeletionException) {
            self::assertSame($document->id, $this->db->fetchOne('SELECT document_id FROM symsvel_user_avatar_operations WHERE id = ?', [$cleanup]));
            self::assertSame($document->id, $this->db->fetchOne('SELECT id FROM symsvel_document_deletions WHERE id = ?', [$document->id]));
            self::assertNull($this->relations->current(12));
        }
    }

    private function png(): string
    {
        return base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+a0uUAAAAASUVORK5CYII=', true);
    }

    private function file(string $bytes, string $name): UploadedFile
    {
        $path = tempnam($this->root, 'upload-');
        file_put_contents($path, $bytes);

        return new UploadedFile($path, $name, 'image/jpeg', UPLOAD_ERR_OK, true);
    }
}
