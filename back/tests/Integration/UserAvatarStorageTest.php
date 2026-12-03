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

final class UserAvatarStorageTest extends TestCase
{
    private Connection $db;
    private LocalStorageOperator $disk;
    private DocumentService $documents;
    private UserAvatarStorage $avatars;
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
        (new Version20261202120000($this->db, new NullLogger()))->up($schema);
        (new Version20261202140000($this->db, new NullLogger()))->up($schema);
        foreach ($schema->toSql($this->db->getDatabasePlatform()) as $sql) {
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
