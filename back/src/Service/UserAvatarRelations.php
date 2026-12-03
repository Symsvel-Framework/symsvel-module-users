<?php

declare(strict_types=1);

namespace SymSvel\Module\Users\Service;

use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Types\Types;
use SymSvel\Module\Documents\Document;
use SymSvel\Module\Documents\DocumentService;
use SymSvel\Module\Documents\DocumentVisibility;

/**
 * Durable Users-owned attachment operations. Authorization belongs to the
 * calling business controller or retention owner. Never accept a document ID
 * from the browser as a grant.
 */
final readonly class UserAvatarRelations
{
    private const LINKS = 'symsvel_user_avatars';
    private const OPERATIONS = 'symsvel_user_avatar_operations';

    public function __construct(private Connection $db, private DocumentService $documents)
    {
    }

    public function current(int $userId): ?Document
    {
        $id = $this->db->fetchOne(
            'SELECT a.document_id FROM '.self::LINKS.' a JOIN symsvel_users u ON u.id = a.user_id'
            .' WHERE a.user_id = ? AND u.anonymized_at IS NULL',
            [$userId],
        );

        return is_string($id) ? $this->documents->find($id) : null;
    }

    /** Existing non-neutralized account, including disabled accounts in BO. */
    public function ownerAvailable(int $userId): bool
    {
        return $this->db->fetchOne(
            'SELECT id FROM symsvel_users WHERE id = ? AND anonymized_at IS NULL', [$userId],
        ) !== false;
    }

    /** Persist the intent before Documents can write bytes. */
    public function beginUpload(int $userId): string
    {
        $this->assertIndependent();
        return $this->db->transactional(function () use ($userId): string {
            $this->lockOwner($userId, true);
            $this->assertNoCreation($userId);
            $id = $this->newIntent($userId, 'creating', null);

            return $id;
        });
    }

    /**
     * Call only after a definitely pre-reservation validation failure. Never
     * discard the intent after an ambiguous Documents or database exception.
     */
    public function cancelUnstartedUpload(int $userId, string $operation): void
    {
        $this->assertIndependent();
        if (1 !== $this->db->delete(self::OPERATIONS, [
            'id' => $operation, 'user_id' => $userId, 'phase' => 'creating', 'document_id' => null,
        ])) {
            throw new \DomainException('Avatar operation no longer cancellable.');
        }
    }

    /**
     * Atomically attach a completed document and queue any previous avatar for
     * cleanup. The returned intent, if any, may be processed after commit.
     */
    public function attach(int $userId, string $operation, Document $document): ?string
    {
        $this->assertIndependent();
        return $this->db->transactional(function () use ($userId, $operation, $document): ?string {
            $this->lockOwner($userId, true);
            $this->assertCreationDocument($userId, $operation, $document);

            $previous = $this->db->fetchOne('SELECT document_id FROM '.self::LINKS.' WHERE user_id = ?', [$userId]);
            if ($previous === false) {
                $this->db->insert(self::LINKS, ['user_id' => $userId, 'document_id' => $document->id]);
                $this->db->delete(self::OPERATIONS, ['id' => $operation]);

                return null;
            }

            $this->db->update(self::LINKS, ['document_id' => $document->id], ['user_id' => $userId]);
            $this->db->update(self::OPERATIONS, ['phase' => 'cleanup', 'document_id' => $previous], ['id' => $operation]);

            return $operation;
        });
    }

    /**
     * A known successful upload whose request lost authorization must not
     * become the current avatar. Preserve a cleanup intent before deletion.
     * Never invoke this to guess the outcome of an ambiguous attach commit.
     */
    public function abandonUpload(int $userId, string $operation, Document $document): void
    {
        $this->assertIndependent();
        $this->db->transactional(function () use ($userId, $operation, $document): void {
            $this->lockOwner($userId, false);
            $this->assertCreationDocument($userId, $operation, $document);
            $this->db->update(self::OPERATIONS, ['phase' => 'cleanup', 'document_id' => $document->id], ['id' => $operation]);
        });
    }

    private function assertCreationDocument(int $userId, string $operation, Document $document): void
    {
        $intent = $this->db->fetchAssociative(
            'SELECT user_id, phase, document_id FROM '.self::OPERATIONS.' WHERE id = ?', [$operation],
        );
        if ($intent === false || (int) $intent['user_id'] !== $userId
            || $intent['phase'] !== 'creating' || $intent['document_id'] !== null) {
            throw new \DomainException('Avatar operation no longer attachable.');
        }

        $policy = UserAvatarStorage::policy();
        $extension = $policy->allowedTypes[$document->mimeType] ?? null;
        $expected = 'users/'.$userId.'/avatars/'.$operation.'/'.$document->id.'.'.$extension;
        $stored = $this->documents->find($document->id);
        if ($extension === null || $document->size > $policy->maxBytes
            || $document->visibility !== DocumentVisibility::PRIVATE || $document->storageKey !== $expected
            || $stored === null || $stored != $document) {
            throw new \DomainException('Document does not belong to this avatar operation.');
        }
    }

    /** Standalone profile or BO removal; physical deletion is separate. */
    public function detach(int $userId): ?string
    {
        $this->assertIndependent();

        return $this->db->transactional(fn (): ?string => $this->detachInTransaction($userId));
    }

    /**
     * Join the account owner's transaction before deletion or anonymization.
     * The intent must commit with the detach and the account mutation.
     */
    public function detachInTransaction(int $userId): ?string
    {
        if (!$this->db->isTransactionActive()) {
            throw new \LogicException('Account transaction required.');
        }

        $this->lockOwner($userId, false);
        $this->assertNoCreation($userId);
        $previous = $this->db->fetchOne('SELECT document_id FROM '.self::LINKS.' WHERE user_id = ?', [$userId]);
        if ($previous === false) {
            return null;
        }
        $intent = $this->newIntent($userId, 'cleanup', (string) $previous);
        $this->db->delete(self::LINKS, ['user_id' => $userId]);

        return $intent;
    }

    /**
     * Use only outside any enclosing transaction. The restrictive FK is the
     * final safety net against deleting an attached document. Keep the intent
     * when Documents reports an ambiguous deletion; maintenance must reconcile
     * its durable deletion first. Retrying after a completed deletion is safe.
     */
    public function cleanup(string $operation): void
    {
        $this->assertIndependent();
        $row = $this->db->fetchAssociative(
            'SELECT phase, document_id FROM '.self::OPERATIONS.' WHERE id = ?', [$operation],
        );
        if ($row === false) {
            return;
        }
        if ($row['phase'] !== 'cleanup' || !is_string($row['document_id'])) {
            throw new \DomainException('Avatar operation is not ready for cleanup.');
        }
        $document = $row['document_id'];
        if ($this->db->fetchOne('SELECT user_id FROM '.self::LINKS.' WHERE document_id = ?', [$document]) !== false) {
            throw new \DomainException('Avatar document is still attached.');
        }

        $this->documents->delete($document);
        $this->db->delete(self::OPERATIONS, ['id' => $operation, 'phase' => 'cleanup', 'document_id' => $document]);
    }

    /**
     * After an account transaction commits, retry all its detached avatars,
     * including cleanup intents left by older replacements. Failures must
     * remain visible to maintenance, not turn a committed account mutation
     * into a misleading rollback or block cleanup of independent documents.
     */
    public function cleanupOwner(int $userId, LoggerInterface $logger): void
    {
        $this->assertIndependent();
        try {
            $operations = $this->db->fetchFirstColumn(
                'SELECT id FROM '.self::OPERATIONS.' WHERE user_id = ? AND phase = ? ORDER BY id',
                [$userId, 'cleanup'],
            );
        } catch (\Exception $error) {
            $logger->error('Avatar cleanup inventory unavailable after account treatment.', [
                'user_id' => $userId, 'exception_type' => $error::class,
            ]);
            return;
        }

        foreach ($operations as $operation) {
            try {
                $this->cleanup((string) $operation);
            } catch (\Exception $error) {
                // No original filename, storage path or personal data in logs.
                $logger->error('Avatar cleanup deferred after account treatment.', [
                    'operation' => (string) $operation, 'exception_type' => $error::class,
                ]);
            }
        }
    }

    private function assertIndependent(): void
    {
        if (!$this->db->isAutoCommit() || $this->db->isTransactionActive()) {
            throw new \LogicException('Avatar operation requires an independent transaction.');
        }
    }

    private function lockOwner(int $userId, bool $requireEnabled): void
    {
        $sql = 'SELECT enabled, anonymized_at FROM symsvel_users WHERE id = ?';
        if ($this->db->getDatabasePlatform() instanceof SQLitePlatform) {
            $this->db->executeStatement('UPDATE symsvel_users SET id = id WHERE id = ?', [$userId]);
        } else {
            $sql .= ' FOR UPDATE';
        }

        $row = $this->db->fetchAssociative($sql, [$userId]);
        // DBAL may return native booleans or string/integer representations.
        if ($row === false || $row['anonymized_at'] !== null
            || ($requireEnabled && !in_array($row['enabled'], [true, 1, '1', 't', 'true'], true))) {
            throw new \DomainException('Avatar owner unavailable.');
        }
    }

    private function assertNoCreation(int $userId): void
    {
        if ($this->db->fetchOne(
            'SELECT id FROM '.self::OPERATIONS.' WHERE user_id = ? AND phase = ?', [$userId, 'creating'],
        ) !== false) {
            throw new UserAvatarBusy('Avatar creation already in progress.');
        }
    }

    private function newIntent(int $userId, string $phase, ?string $documentId): string
    {
        $id = bin2hex(random_bytes(16));
        $this->db->insert(self::OPERATIONS, [
            'id' => $id,
            'user_id' => $userId,
            'phase' => $phase,
            'document_id' => $documentId,
            'created_at' => new \DateTimeImmutable('now', new \DateTimeZone('UTC')),
        ], ['created_at' => Types::DATETIME_IMMUTABLE]);

        return $id;
    }
}
