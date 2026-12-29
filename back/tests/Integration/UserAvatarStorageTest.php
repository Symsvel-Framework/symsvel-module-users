<?php

declare(strict_types=1);

namespace SymSvel\Module\Users\Tests\Integration;

use Composer\InstalledVersions;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Translation\Loader\ArrayLoader;
use Symfony\Component\Translation\Translator;
use SymSvel\Module\Acls\Access\BoAccessDecision;
use SymSvel\Module\Acls\Access\BoAccessGate;
use SymSvel\Module\Auth\Identity\AuthenticatedTokenResolver;
use SymSvel\Module\Auth\Identity\ContextIdentityProvider;
use SymSvel\Module\Auth\Schema\AuthTokenSchema;
use SymSvel\Module\Auth\Token\AccessTokenVerifier;
use SymSvel\Module\Auth\Token\DbalTokenStore;
use SymSvel\Module\Auth\Token\TokenFactory;
use SymSvel\Module\Auth\Token\TokenIssuer;
use SymSvel\Module\Auth\Token\TokenSubject;
use SymSvel\Module\Documents\Http\DocumentErrorTranslator;
use SymSvel\Module\Documents\Http\DocumentResponseFactory;
use SymSvel\Module\Users\Auth\UserIdentityProvider;
use SymSvel\Module\Users\Controller\UserAvatarController;
use SymSvel\Module\Users\Entity\User;
use DoctrineMigrations\Version20261202120000;
use DoctrineMigrations\Version20261202140000;
use DoctrineMigrations\Version20261215070000;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Psr\Log\LoggerInterface;
use SymSvel\Module\Auth\Schema\AppInvitationSchema;
use SymSvel\Module\Auth\Schema\EmailVerificationSchema;
use SymSvel\Module\Auth\Schema\PasswordResetSchema;
use SymSvel\Module\Auth\Schema\ProfileEmailChangeSchema;
use SymSvel\Module\Auth\Token\AppPrincipalSecurityData;
use SymSvel\Module\Auth\Token\TokenSessionRevoker;
use SymSvel\Module\Users\Service\UserAdministration;
use SymSvel\Module\Users\Service\UserAnonymization;
use SymSvel\Module\Users\Service\UserAvatarBusy;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use SymSvel\Module\Documents\DocumentService;
use SymSvel\Module\Documents\DocumentVisibility;
use SymSvel\Module\Documents\Persistence\DocumentRepository;
use SymSvel\Module\Documents\Storage\LocalStorageOperator;
use SymSvel\Module\Documents\Storage\StorageSpace;
use SymSvel\Module\Documents\Storage\StorageUrlResolver;
use SymSvel\Module\Users\Service\UserAvatarStorage;
use SymSvel\Module\Users\Service\UserAvatarRelations;
use SymSvel\Module\Users\Recovery\UserAvatarRecovery;
use SymSvel\Module\Documents\Document;
use SymSvel\Module\Documents\Recovery\DocumentRecovery;
use SymSvel\Module\Documents\Recovery\RecoveryStatus;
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
        require_once $path.'/Migration/Version20261215070000.php';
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
        AuthTokenSchema::apply($schema);
        AppInvitationSchema::apply($schema);
        EmailVerificationSchema::apply($schema);
        PasswordResetSchema::apply($schema);
        ProfileEmailChangeSchema::apply($schema);
        (new Version20261202120000($this->db, new NullLogger()))->up($schema);
        (new Version20261202140000($this->db, new NullLogger()))->up($schema);
        (new Version20261215070000($this->db, new NullLogger()))->up($schema);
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

    public function testAvatarTablesRemainOwnedButAreNotOrmManaged(): void
    {
        $manifest = json_decode((string) file_get_contents(dirname(__DIR__, 3).'/module.json'), true, 32, JSON_THROW_ON_ERROR);
        self::assertSame(['symsvel_users', 'symsvel_user_avatars', 'symsvel_user_avatar_operations'], $manifest['tables']);
        self::assertSame(['symsvel_user_avatars', 'symsvel_user_avatar_operations'], $manifest['manualTables']);
        self::assertTrue($this->db->createSchemaManager()->tablesExist($manifest['tables']));
        $metadata = ORMSetup::createAttributeMetadataConfiguration([dirname((new \ReflectionClass(User::class))->getFileName())], true);
        $metadata->enableNativeLazyObjects(true);
        $em = new EntityManager($this->db, $metadata);
        $desired = (new \Doctrine\ORM\Tools\SchemaTool($em))->getSchemaFromMetadata($em->getMetadataFactory()->getAllMetadata());
        self::assertTrue($desired->hasTable('symsvel_users'));
        foreach ($manifest['manualTables'] as $table) {
            self::assertFalse($desired->hasTable($table));
        }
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

    public function testAuthenticatedAppAndBoRoutesUseOnlyOwningAccountAndNativeAcl(): void
    {
        $this->db->executeStatement('UPDATE symsvel_users SET email_verified_at = ?',['2026-12-01 11:00:00']);
        $config = ORMSetup::createAttributeMetadataConfiguration([dirname((new \ReflectionClass(User::class))->getFileName())], true);
        $config->enableNativeLazyObjects(true);
        $em = new EntityManager($this->db, $config);
        $tokens = new DbalTokenStore($this->db);
        $issuer = new TokenIssuer($tokens, new TokenFactory());
        $now = new \DateTimeImmutable();
        $a = $issuer->issue(new TokenSubject('app', 12), $now)->access->raw;
        $b = $issuer->issue(new TokenSubject('app', 34), $now)->access->raw;
        $boToken = $issuer->issue(new TokenSubject('bo', 12), $now)->access->raw;
        $resolver = new AuthenticatedTokenResolver(new AccessTokenVerifier($tokens), new ContextIdentityProvider([new UserIdentityProvider($em)]));
        // The ACL adapter is the existing BO boundary; only its decision is
        // simulated here. Native BO authorization is qualified by host CT.
        $gate = $this->createMock(BoAccessGate::class);
        $gate->method('check')->willReturnCallback(static function (Request $request, string $resource, string $action): BoAccessDecision {
            self::assertSame('users', $resource);
            self::assertContains($action, ['list', 'update']);
            return match ($request->headers->get('Authorization')) {
                'Bearer bo-reader' => $action === 'list' ? new BoAccessDecision(200, 1, 'ROLE_READER') : new BoAccessDecision(403),
                'Bearer bo-editor' => new BoAccessDecision(200, 1, 'ROLE_ADMIN'),
                default => new BoAccessDecision(401),
            };
        });
        $translator = new Translator('en');
        $controller = new UserAvatarController(
            $resolver, $gate, $this->relations, $this->avatars,
            new DocumentResponseFactory($this->documents), new DocumentErrorTranslator($translator), new NullLogger(),
        );

        $request = static fn (string $token, string $method = 'GET', array $query = [], array $form = [], array $files = []): Request =>
            new Request($query, $form, [], [], $files, [
                'HTTP_AUTHORIZATION' => 'Bearer '.$token,
                'REQUEST_METHOD' => $method,
                'CONTENT_TYPE' => 'multipart/form-data; boundary=fixture',
            ]);

        self::assertSame(401, $controller->appShow($request(''))->getStatusCode());
        self::assertSame(401, $controller->appShow($request($boToken))->getStatusCode());
        self::assertSame(200, $controller->appShow($request($a))->getStatusCode());
        self::assertSame(['data' => null], json_decode($controller->appShow($request($a))->getContent(), true));
        self::assertSame(400, $controller->appUpload($request($a, 'POST', [], ['user_id' => 34], ['file' => $this->file($this->png(), 'a.png')]))->getStatusCode());
        self::assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM symsvel_documents'));

        $first = $controller->appUpload($request($a, 'POST', [], [], ['file' => $this->file($this->png(), 'a.png')]));
        self::assertSame(200, $first->getStatusCode());
        $item = json_decode($first->getContent(), true)['data'];
        self::assertSame(['id', 'originalName', 'mimeType', 'size', 'visibility'], array_keys($item));
        self::assertSame('private', $item['visibility']);
        self::assertSame('image/png', $item['mimeType']);
        self::assertSame($item['id'], $this->relations->current(12)?->id);
        self::assertNull($this->relations->current(34));

        $preview = $controller->appPreview($request($a));
        self::assertSame(200, $preview->getStatusCode());
        self::assertSame('image/png', $preview->headers->get('Content-Type'));
        self::assertTrue($preview->headers->hasCacheControlDirective('no-store'));
        ob_start();
        try {
            $preview->sendContent();
            self::assertSame($this->png(), ob_get_contents());
        } finally {
            ob_end_clean();
        }

        self::assertSame(404, $controller->appPreview($request($b))->getStatusCode());
        self::assertSame(400, $controller->appPreview($request($b, 'GET', ['document_id' => $item['id']]))->getStatusCode());
        self::assertSame(400, $controller->appDelete($request($b, 'DELETE', ['user_id' => 12]))->getStatusCode());
        self::assertSame(401, $controller->boShow($request($a), 12)->getStatusCode());
        self::assertSame(403, $controller->boDelete($request('bo-reader', 'DELETE'), 12)->getStatusCode());
        self::assertSame(200, $controller->boShow($request('bo-reader'), 12)->getStatusCode());
        self::assertSame(404, $controller->boShow($request('bo-reader'), 999)->getStatusCode());

        $invalid = $controller->appUpload($request($a, 'POST', [], [], ['file' => $this->file('Not an image.', 'fake.png')]));
        self::assertSame(400, $invalid->getStatusCode());
        self::assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM symsvel_user_avatar_operations'));
        self::assertSame($item['id'], $this->relations->current(12)?->id);
        $replacement = $controller->boUpload($request('bo-editor', 'POST', [], [], ['file' => $this->file($this->png(), 'replacement.png')]), 12);
        self::assertSame(200, $replacement->getStatusCode());
        self::assertNull($this->documents->find($item['id']));
        $other = $controller->appUpload($request($b, 'POST', [], [], ['file' => $this->file($this->png(), 'b.png')]));
        self::assertSame(200, $other->getStatusCode());
        $otherId = $this->relations->current(34)?->id;
        self::assertSame(200, $controller->appDelete($request($a, 'DELETE'))->getStatusCode());
        self::assertNull($this->relations->current(12));
        self::assertSame($otherId, $this->relations->current(34)?->id);
        self::assertSame(200, $controller->boDelete($request('bo-editor', 'DELETE'), 34)->getStatusCode());
        self::assertNull($this->relations->current(34));
        self::assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM symsvel_documents'));

        $tokens->revokeSubject(new TokenSubject('app', 12), new \DateTimeImmutable());
        self::assertSame(401, $controller->appUpload($request($a, 'POST', [], [], ['file' => $this->file($this->png(), 'a.png')]))->getStatusCode());
        $em->close();
    }

    public function testAbandonKnownUploadRetainsPreviousAvatarAndDeletesOnlyNewDocument(): void
    {
        $firstOperation = $this->relations->beginUpload(12);
        $first = $this->avatars->upload(12, $firstOperation, $this->file($this->png(), 'first.png'));
        $this->relations->attach(12, $firstOperation, $first);

        $operation = $this->relations->beginUpload(12);
        $unattached = $this->avatars->upload(12, $operation, $this->file($this->png(), 'second.png'));
        $this->relations->abandonUpload(12, $operation, $unattached);
        $this->relations->cleanup($operation);

        self::assertSame($first->id, $this->relations->current(12)?->id);
        self::assertNull($this->documents->find($unattached->id));
        self::assertTrue($this->disk->exists(StorageSpace::PRIVATE, $first->storageKey));
    }

    public function testActualBoAccountDeletionDetachesAndCleansOnlyItsOwnAvatar(): void
    {
        $first = $this->attachAvatar(12);
        $other = $this->attachAvatar(34);
        $admin = new UserAdministration(
            $this->db, new TokenSessionRevoker(new DbalTokenStore($this->db)), $this->relations, new NullLogger(),
        );

        $admin->delete(12);
        self::assertFalse($this->db->fetchOne('SELECT id FROM symsvel_users WHERE id = 12'));
        self::assertNull($this->documents->find($first->id));
        self::assertFalse($this->disk->exists(StorageSpace::PRIVATE, $first->storageKey));
        self::assertSame($other->id, $this->relations->current(34)?->id);
        self::assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM symsvel_user_avatar_operations'));
    }

    public function testActualGdprAnonymizationAndDeletionCleanAvatarsAfterAuthorization(): void
    {
        $first = $this->attachAvatar(12);
        $other = $this->attachAvatar(34);
        $owner = new UserAnonymization(
            $this->db, new TokenSessionRevoker(new DbalTokenStore($this->db)),
            new AppPrincipalSecurityData($this->db), $this->relations, new NullLogger(),
        );
        $activity = new \DateTimeImmutable('2026-12-01 10:00:00 UTC');
        $now = new \DateTimeImmutable('2027-12-03 10:00:00 UTC');
        try {
            $owner->anonymize(12, '12@example.test', $activity, $now, static fn () => false);
            self::fail('Unauthorized retention treatment must roll back.');
        } catch (\DomainException) {
            self::assertSame($first->id, $this->relations->current(12)?->id);
            self::assertTrue($this->disk->exists(StorageSpace::PRIVATE, $first->storageKey));
            self::assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM symsvel_user_avatar_operations'));
        }

        self::assertTrue($owner->anonymize(12, '12@example.test', $activity, $now, static fn () => true));
        self::assertNotNull($this->db->fetchOne('SELECT anonymized_at FROM symsvel_users WHERE id = 12'));
        self::assertNull($this->relations->current(12));
        self::assertNull($this->documents->find($first->id));
        self::assertFalse($this->disk->exists(StorageSpace::PRIVATE, $first->storageKey));
        self::assertSame($other->id, $this->relations->current(34)?->id);

        self::assertTrue($owner->deleteInactive(34, '34@example.test', $activity, $now, static fn () => true));
        self::assertFalse($this->db->fetchOne('SELECT id FROM symsvel_users WHERE id = 34'));
        self::assertNull($this->documents->find($other->id));
        self::assertFalse($this->disk->exists(StorageSpace::PRIVATE, $other->storageKey));
        self::assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM symsvel_user_avatar_operations'));
    }

    public function testAccountMutationRefusesInFlightAvatarAndRetainsFailureEvidence(): void
    {
        $first = $this->attachAvatar(12);
        $operation = $this->relations->beginUpload(12);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error')
            ->with('Avatar cleanup deferred after account treatment.', self::callback(static fn (array $context): bool =>
                isset($context['operation'], $context['exception_type']) && count($context) === 2));
        $admin = new UserAdministration(
            $this->db, new TokenSessionRevoker(new DbalTokenStore($this->db)), $this->relations, $logger,
        );
        try {
            $admin->delete(12);
            self::fail('Account deletion must not overtake an unfinished upload.');
        } catch (UserAvatarBusy) {
            self::assertSame($first->id, $this->relations->current(12)?->id);
            self::assertSame('12@example.test', $this->db->fetchOne('SELECT email FROM symsvel_users WHERE id = 12'));
        }
        $this->relations->cancelUnstartedUpload(12, $operation);
        self::assertTrue($this->disk->delete(StorageSpace::PRIVATE, $first->storageKey));

        // Account deletion commits even though physical cleanup is ambiguous.
        $admin->delete(12);
        self::assertFalse($this->db->fetchOne('SELECT id FROM symsvel_users WHERE id = 12'));
        self::assertSame($first->id, $this->db->fetchOne('SELECT document_id FROM symsvel_user_avatar_operations WHERE user_id = 12'));
        self::assertSame($first->id, $this->db->fetchOne('SELECT id FROM symsvel_document_deletions WHERE id = ?', [$first->id]));
    }

    private function attachAvatar(int $owner): \SymSvel\Module\Documents\Document
    {
        $operation = $this->relations->beginUpload($owner);
        $document = $this->avatars->upload($owner, $operation, $this->file($this->png(), 'avatar.png'));
        $this->relations->attach($owner, $operation, $document);

        return $document;
    }

    public function testRecoveryAbandonsReadyAndPendingUploadsWithoutReplacingCurrentAvatar(): void
    {
        $old = $this->attachAvatar(12);
        $other = $this->attachAvatar(34);
        $recovery = $this->avatarRecovery();

        $operation = $this->relations->beginUpload(12);
        $unattached = $this->avatars->upload(12, $operation, $this->file($this->png(), 'interrupted.png'));
        self::assertSame([$operation], $recovery->operationIds());
        self::assertSame([
            'user_id' => 12, 'phase' => 'creating', 'document_id' => $unattached->id,
            'document_phase' => 'ready', 'status' => RecoveryStatus::VERIFIED,
        ], $recovery->inspect($operation));
        $recovery->abandon($operation);
        self::assertNull($this->documents->find($unattached->id));
        self::assertFalse($this->disk->exists(StorageSpace::PRIVATE, $unattached->storageKey));
        self::assertSame($old->id, $this->relations->current(12)?->id);

        $operation = $this->relations->beginUpload(12);
        $pending = $this->pendingAvatar(12, $operation, true);
        self::assertSame('pending', $recovery->inspect($operation)['document_phase']);
        self::assertSame(RecoveryStatus::VERIFIED, $recovery->inspect($operation)['status']);
        $recovery->abandon($operation);
        self::assertNull((new DocumentRepository($this->db))->findPending($pending->id));
        self::assertNull($this->documents->find($pending->id));
        self::assertFalse($this->disk->exists(StorageSpace::PRIVATE, $pending->storageKey));
        self::assertSame($old->id, $this->relations->current(12)?->id);
        self::assertSame($other->id, $this->relations->current(34)?->id);
        self::assertSame([], $recovery->operationIds());
    }

    public function testRecoveryRequiresExplicitAbsenceAndPreservesMismatchingBytes(): void
    {
        $recovery = $this->avatarRecovery();
        $operation = $this->relations->beginUpload(12);
        self::assertSame(RecoveryStatus::NOT_FOUND, $recovery->inspect($operation)['status']);
        $this->assertRecoveryRefused(fn () => $recovery->abandon($operation), 'documents.recovery.absence_not_confirmed');
        $recovery->abandon($operation, true);

        $operation = $this->relations->beginUpload(12);
        $pending = $this->pendingAvatar(12, $operation, false);
        self::assertSame(RecoveryStatus::NOT_VISIBLE, $recovery->inspect($operation)['status']);
        $this->assertRecoveryRefused(fn () => $recovery->abandon($operation), 'documents.recovery.absence_not_confirmed');
        $recovery->abandon($operation, true);
        self::assertNull((new DocumentRepository($this->db))->findPending($pending->id));

        $operation = $this->relations->beginUpload(12);
        $pending = $this->pendingAvatar(12, $operation, true);
        file_put_contents($this->root.'/private/'.$pending->storageKey, str_repeat('x', $pending->size));
        self::assertSame(RecoveryStatus::MISMATCH, $recovery->inspect($operation)['status']);
        $this->assertRecoveryRefused(fn () => $recovery->abandon($operation, true), 'users.avatar.recovery_conflict');
        self::assertNotNull((new DocumentRepository($this->db))->findPending($pending->id));
        self::assertTrue($this->disk->exists(StorageSpace::PRIVATE, $pending->storageKey));
        self::assertSame([$operation], $recovery->operationIds());
    }

    public function testRecoveryUsesDetachedIdNotReplacementFolderAndResumesDeletion(): void
    {
        $old = $this->attachAvatar(12);
        $operation = $this->relations->beginUpload(12);
        $replacement = $this->avatars->upload(12, $operation, $this->file($this->png(), 'replacement.png'));
        self::assertSame($operation, $this->relations->attach(12, $operation, $replacement));
        $recovery = $this->avatarRecovery();
        self::assertSame($old->id, $recovery->inspect($operation)['document_id']);
        $this->assertRecoveryRefused(fn () => $recovery->abandon($operation), 'users.avatar.recovery_conflict');

        // Interrupted native deletion, after its DB transaction.
        (new DocumentRepository($this->db))->requestDeletion($old->id);
        self::assertSame('deletion', $recovery->inspect($operation)['document_phase']);
        self::assertSame(RecoveryStatus::PRESENT, $recovery->inspect($operation)['status']);
        $recovery->cleanup($operation);
        self::assertFalse($this->disk->exists(StorageSpace::PRIVATE, $old->storageKey));
        self::assertSame($replacement->id, $this->relations->current(12)?->id);
        self::assertSame([], $recovery->operationIds());

        $operation = $this->relations->detach(12);
        self::assertNotNull($operation);
        (new DocumentRepository($this->db))->requestDeletion($replacement->id);
        self::assertTrue($this->disk->delete(StorageSpace::PRIVATE, $replacement->storageKey));
        $this->assertRecoveryRefused(fn () => $recovery->cleanup($operation), 'documents.recovery.absence_not_confirmed');
        $recovery->cleanup($operation, true);
        self::assertSame([], $recovery->operationIds());
        self::assertNull((new DocumentRepository($this->db))->findDeletion($replacement->id));
    }

    public function testRecoveryRefusesAttachedDocumentEvenWithCorruptCleanupIntent(): void
    {
        $document = $this->attachAvatar(12);
        $operation = str_repeat('f', 32);
        $this->db->insert('symsvel_user_avatar_operations', [
            'id' => $operation, 'user_id' => 12, 'phase' => 'cleanup',
            'document_id' => $document->id, 'created_at' => '2026-12-03 15:00:00',
        ]);
        $recovery = $this->avatarRecovery();
        $this->assertRecoveryRefused(fn () => $recovery->cleanup($operation, true), 'users.avatar.recovery_conflict');
        self::assertSame($document->id, $this->relations->current(12)?->id);
        self::assertTrue($this->disk->exists(StorageSpace::PRIVATE, $document->storageKey));
        self::assertSame([$operation], $recovery->operationIds());
    }

    private function avatarRecovery(): UserAvatarRecovery
    {
        return new UserAvatarRecovery(
            $this->db, $this->documents,
            new DocumentRecovery(new DocumentRepository($this->db), $this->disk),
            $this->relations,
        );
    }

    private function pendingAvatar(int $owner, string $operation, bool $write): Document
    {
        $id = bin2hex(random_bytes(16));
        $bytes = $this->png();
        $document = new Document(
            $id, 'pending.png', 'users/'.$owner.'/avatars/'.$operation.'/'.$id.'.png',
            'image/png', strlen($bytes), hash('sha256', $bytes), DocumentVisibility::PRIVATE, new \DateTimeImmutable(),
        );
        (new DocumentRepository($this->db))->reserve($document);
        if ($write) {
            $stream = fopen('php://temp', 'w+b');
            fwrite($stream, $bytes);
            rewind($stream);
            try {
                $this->disk->write(StorageSpace::PRIVATE, $document->storageKey, $stream);
            } finally {
                fclose($stream);
            }
        }

        return $document;
    }

    private function assertRecoveryRefused(callable $action, string $key): void
    {
        try {
            $action();
            self::fail('Unsafe recovery must be refused.');
        } catch (\DomainException $error) {
            self::assertSame($key, $error->getMessage());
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
