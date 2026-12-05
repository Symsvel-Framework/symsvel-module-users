<?php

declare(strict_types=1);

namespace SymSvel\Module\Users\Recovery;

use Doctrine\DBAL\Connection;
use SymSvel\Module\Documents\DocumentService;
use SymSvel\Module\Documents\DocumentVisibility;
use SymSvel\Module\Documents\Recovery\DocumentRecovery;
use SymSvel\Module\Documents\Recovery\RecoveryStatus;
use SymSvel\Module\Users\Service\UserAvatarRelations;

/**
 * @internal Users owns the business recovery decision. Tooling must quiesce
 * every writer, qualify the mounted volume and acquire exclusive maintenance
 * access before invoking any mutation. Never registered as an HTTP service.
 */
final readonly class UserAvatarRecovery
{
    private const OPERATIONS = 'symsvel_user_avatar_operations';
    private const LINKS = 'symsvel_user_avatars';

    public function __construct(
        private Connection $db,
        private DocumentService $documents,
        private DocumentRecovery $recovery,
        private UserAvatarRelations $relations,
    ) {
    }

    /** @return list<string> */
    public function operationIds(int $limit = 100, ?string $after = null): array
    {
        if ($limit < 1 || $limit > 1000 || ($after !== null && !$this->validId($after))) {
            throw new \InvalidArgumentException('users.avatar.invalid_recovery_query');
        }
        $query = $this->db->createQueryBuilder()->select('id')->from(self::OPERATIONS)
            ->orderBy('id', 'ASC')->setMaxResults($limit);
        if ($after !== null) {
            $query->where('id > :after')->setParameter('after', $after);
        }

        return $query->executeQuery()->fetchFirstColumn();
    }

    /**
     * Advisory status only. A null document phase is not proof of absence.
     * @return array{user_id: int, phase: string, document_id: ?string, document_phase: ?string, status: RecoveryStatus}
     */
    public function inspect(string $operation): array
    {
        $row = $this->requireOperation($operation);
        $owner = $row['user_id'];
        $documentId = $row['document_id'];
        $phase = $row['phase'];
        $documentPhase = null;
        $status = RecoveryStatus::NOT_FOUND;

        if ($phase === 'creating') {
            $entry = $this->recovery->inspectExclusiveFolder('users/'.$owner.'/avatars/'.$operation);
            if ($entry !== null) {
                if ($entry['visibility'] !== DocumentVisibility::PRIVATE) {
                    $this->conflict();
                }
                $documentId = $entry['id'];
                $documentPhase = $entry['phase'];
                $status = $entry['status'];
            }
        } else {
            // A replacement's operation folder belongs to the NEW attached
            // avatar. Always use the old ID persisted in the cleanup intent.
            $ready = $this->documents->find($documentId);
            if ($ready !== null) {
                if ($ready->visibility !== DocumentVisibility::PRIVATE
                    || !str_starts_with($ready->storageKey, 'users/'.$owner.'/avatars/')) {
                    $this->conflict();
                }
                $documentPhase = 'ready';
                $status = $this->recovery->inspectReady($documentId);
            } else {
                $pending = $this->recovery->inspectCreation($documentId);
                if ($pending !== RecoveryStatus::NOT_FOUND) {
                    $this->conflict();
                }
                $deletion = $this->recovery->inspectDeletion($documentId);
                if ($deletion !== RecoveryStatus::NOT_FOUND) {
                    $documentPhase = 'deletion';
                    $status = $deletion;
                }
            }
        }

        if ($documentId !== null) {
            $this->assertDetached($documentId);
        }

        return [
            'user_id' => $owner, 'phase' => $phase, 'document_id' => $documentId,
            'document_phase' => $documentPhase, 'status' => $status,
        ];
    }

    /**
     * Explicitly abandon a creation. Never publish or attach it to the account.
     * When bytes are independently confirmed absent, the operator must also
     * have examined the operation directory and any abandoned staging files.
     */
    public function abandon(string $operation, bool $absenceConfirmed = false): void
    {
        $this->assertMaintenanceContext();
        $entry = $this->inspect($operation);
        if ($entry['phase'] !== 'creating') {
            $this->conflict();
        }
        $owner = $entry['user_id'];
        $id = $entry['document_id'];

        if ($entry['document_phase'] === null) {
            $this->requireAbsence($absenceConfirmed);
            $this->relations->cancelUnstartedUpload($owner, $operation);
            return;
        }

        if ($entry['document_phase'] === 'pending') {
            if ($entry['status'] === RecoveryStatus::NOT_VISIBLE) {
                $this->requireAbsence($absenceConfirmed);
                $this->recovery->discardConfirmedMissingCreation($id);
                $this->relations->cancelUnstartedUpload($owner, $operation);
                return;
            }
            if ($entry['status'] !== RecoveryStatus::VERIFIED) {
                $this->conflict();
            }
            // Native promotion is only an intermediate metadata step before
            // compensation; the business relationship remains unchanged.
            $this->recovery->recoverCreation($id);
        } elseif ($entry['document_phase'] !== 'ready' || $entry['status'] !== RecoveryStatus::VERIFIED) {
            $this->conflict();
        }

        $document = $this->documents->find($id);
        if ($document === null) {
            $this->conflict();
        }
        $this->relations->abandonUpload($owner, $operation, $document);
        $this->relations->cleanup($operation);
    }

    /** Resume only the detached document explicitly named by a cleanup intent. */
    public function cleanup(string $operation, bool $absenceConfirmed = false): void
    {
        $this->assertMaintenanceContext();
        $entry = $this->inspect($operation);
        if ($entry['phase'] !== 'cleanup') {
            $this->conflict();
        }
        $id = $entry['document_id'];
        if ($entry['document_phase'] === 'deletion') {
            if ($entry['status'] === RecoveryStatus::PRESENT) {
                $this->recovery->resumeDeletion($id);
            } elseif ($entry['status'] === RecoveryStatus::NOT_VISIBLE) {
                $this->requireAbsence($absenceConfirmed);
                $this->recovery->acknowledgeConfirmedMissingDeletion($id);
            } else {
                $this->conflict();
            }
        } elseif ($entry['document_phase'] === null) {
            $this->requireAbsence($absenceConfirmed);
        } elseif ($entry['document_phase'] !== 'ready' || $entry['status'] !== RecoveryStatus::VERIFIED) {
            $this->conflict();
        }

        $this->relations->cleanup($operation);
    }

    /** @return array{user_id: int, phase: string, document_id: ?string} */
    private function requireOperation(string $operation): array
    {
        if (!$this->validId($operation)) {
            throw new \InvalidArgumentException('users.avatar.invalid_recovery_query');
        }
        $row = $this->db->fetchAssociative(
            'SELECT user_id, phase, document_id FROM '.self::OPERATIONS.' WHERE id = ?', [$operation],
        );
        if ($row === false) {
            throw new \DomainException('users.avatar.operation_not_found');
        }
        $owner = filter_var($row['user_id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($owner === false || !in_array($row['phase'], ['creating', 'cleanup'], true)
            || ($row['phase'] === 'creating' && $row['document_id'] !== null)
            || ($row['phase'] === 'cleanup' && (!is_string($row['document_id']) || !$this->validId($row['document_id'])))) {
            $this->conflict();
        }

        return ['user_id' => $owner, 'phase' => $row['phase'], 'document_id' => $row['document_id']];
    }

    private function assertDetached(string $document): void
    {
        if ($this->db->fetchOne('SELECT user_id FROM '.self::LINKS.' WHERE document_id = ?', [$document]) !== false) {
            $this->conflict();
        }
    }

    private function assertMaintenanceContext(): void
    {
        if (PHP_SAPI !== 'cli' || !$this->db->isAutoCommit() || $this->db->isTransactionActive()) {
            throw new \DomainException('users.avatar.maintenance_required');
        }
    }

    private function requireAbsence(bool $confirmed): void
    {
        if (!$confirmed) {
            throw new \DomainException('documents.recovery.absence_not_confirmed');
        }
    }

    private function validId(string $id): bool
    {
        return 1 === preg_match('/\A[0-9a-f]{32}\z/D', $id);
    }

    private function conflict(): never
    {
        throw new \DomainException('users.avatar.recovery_conflict');
    }
}
