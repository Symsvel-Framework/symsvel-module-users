<?php

declare(strict_types=1);

namespace SymSvel\Module\Users\Service;

use Symfony\Component\HttpFoundation\File\UploadedFile;
use SymSvel\Module\Documents\Document;
use SymSvel\Module\Documents\DocumentService;
use SymSvel\Module\Documents\DocumentVisibility;
use SymSvel\Module\Documents\UploadPolicy;

/**
 * Users-owned avatar storage policy, not an authorization boundary.
 * Only an authorized business operation may invoke this internal service.
 */
final readonly class UserAvatarStorage
{
    public const MAX_BYTES = 2 * 1024 * 1024;

    private const TYPES = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
    ];

    public function __construct(private DocumentService $documents)
    {
    }

    public static function policy(): UploadPolicy
    {
        return new UploadPolicy(self::MAX_BYTES, self::TYPES);
    }

    /**
     * The owner and operation identifier are server-selected, never client input.
     * Each operation uses an independent folder so an interrupted attachment can
     * be correlated with its durable business intent during maintenance.
     */
    public function upload(int $userId, string $operationId, UploadedFile $file): Document
    {
        if ($userId < 1 || preg_match('/\A[0-9a-f]{32}\z/D', $operationId) !== 1) {
            throw new \InvalidArgumentException('Invalid internal avatar operation.');
        }

        return $this->documents->upload(
            $file,
            DocumentVisibility::PRIVATE,
            self::policy(),
            'users/{user}/avatars/{operation}',
            ['user' => $userId, 'operation' => $operationId],
        );
    }
}
