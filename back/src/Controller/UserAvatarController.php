<?php

declare(strict_types=1);

namespace SymSvel\Module\Users\Controller;

use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use SymSvel\Module\Acls\Access\BoAccessGate;
use SymSvel\Module\Auth\Identity\AuthenticatedTokenResolver;
use SymSvel\Module\Documents\Document;
use SymSvel\Module\Documents\Http\DocumentErrorTranslator;
use SymSvel\Module\Documents\Http\DocumentResponseFactory;
use SymSvel\Module\Users\Service\UserAvatarRelations;
use SymSvel\Module\Users\Service\UserAvatarStorage;

/** Users owns the authorization and business relationship, never Documents. */
final readonly class UserAvatarController
{
    public function __construct(
        private AuthenticatedTokenResolver $tokens,
        private BoAccessGate $bo,
        private UserAvatarRelations $relations,
        private UserAvatarStorage $storage,
        private DocumentResponseFactory $responses,
        private DocumentErrorTranslator $errors,
        private LoggerInterface $logger,
    ) {
    }

    #[Route('/api/users/profile/avatar', name: 'symsvel_users_avatar_self', methods: ['GET'])]
    public function appShow(Request $request): Response
    {
        $id = $this->self($request);
        return $id === null ? self::failure(401) : $this->show($request, $id);
    }

    #[Route('/api/users/profile/avatar/preview', name: 'symsvel_users_avatar_self_preview', methods: ['GET'])]
    public function appPreview(Request $request): Response
    {
        $id = $this->self($request);
        return $id === null ? self::failure(401) : $this->preview($request, $id);
    }

    #[Route('/api/users/profile/avatar', name: 'symsvel_users_avatar_self_upload', methods: ['POST'])]
    public function appUpload(Request $request): Response
    {
        $id = $this->self($request);
        return $id === null ? self::failure(401) : $this->upload(
            $request, $id, fn (): int => $this->self($request) === $id ? 200 : 401,
        );
    }

    #[Route('/api/users/profile/avatar', name: 'symsvel_users_avatar_self_delete', methods: ['DELETE'])]
    public function appDelete(Request $request): Response
    {
        $id = $this->self($request);
        return $id === null ? self::failure(401) : $this->remove($request, $id);
    }

    #[Route('/apibo/users/{id<\d+>}/avatar', name: 'symsvel_users_avatar_bo', methods: ['GET'])]
    public function boShow(Request $request, int $id): Response
    {
        $decision = $this->bo->check($request, 'users', 'list');
        return $decision->allowed() ? $this->show($request, $id) : self::failure($decision->status);
    }

    #[Route('/apibo/users/{id<\d+>}/avatar/preview', name: 'symsvel_users_avatar_bo_preview', methods: ['GET'])]
    public function boPreview(Request $request, int $id): Response
    {
        $decision = $this->bo->check($request, 'users', 'list');
        return $decision->allowed() ? $this->preview($request, $id) : self::failure($decision->status);
    }

    #[Route('/apibo/users/{id<\d+>}/avatar', name: 'symsvel_users_avatar_bo_upload', methods: ['POST'])]
    public function boUpload(Request $request, int $id): Response
    {
        $decision = $this->bo->check($request, 'users', 'update');
        return $decision->allowed() ? $this->upload(
            $request, $id, fn (): int => $this->bo->check($request, 'users', 'update')->status,
        ) : self::failure($decision->status);
    }

    #[Route('/apibo/users/{id<\d+>}/avatar', name: 'symsvel_users_avatar_bo_delete', methods: ['DELETE'])]
    public function boDelete(Request $request, int $id): Response
    {
        $decision = $this->bo->check($request, 'users', 'update');
        return $decision->allowed() ? $this->remove($request, $id) : self::failure($decision->status);
    }

    private function self(Request $request): ?int
    {
        if (!preg_match('/^Bearer ([A-Za-z0-9_-]{43})$/D', $request->headers->get('Authorization', ''), $matches)) {
            return null;
        }

        return $this->tokens->resolve(
            $matches[1], 'app', new \DateTimeImmutable('now', new \DateTimeZone('UTC')),
        )?->id;
    }

    private function show(Request $request, int $id): Response
    {
        if (!$this->emptyRequest($request)) {
            return self::failure(400);
        }
        try {
            if (!$this->relations->ownerAvailable($id)) {
                return self::failure(404);
            }
            $document = $this->relations->current($id);
            return self::reply(['data' => $document === null ? null : self::present($document)]);
        } catch (\Exception $error) {
            return $this->unavailable($error);
        }
    }

    private function preview(Request $request, int $id): Response
    {
        if (!$this->emptyRequest($request)) {
            return self::failure(400);
        }
        try {
            $document = $this->relations->current($id);
            if ($document === null) {
                return self::failure(404);
            }
            return $this->responses->privatePreview($document->id);
        } catch (\InvalidArgumentException|\RuntimeException $error) {
            // Missing or inaccessible bytes are never disclosed as a path or
            // an infrastructure error to the caller.
            return self::failure(404);
        } catch (\Exception $error) {
            return $this->unavailable($error);
        }
    }

    /** @param callable(): int $reauthorize */
    private function upload(Request $request, int $id, callable $reauthorize): Response
    {
        // Only a multipart file is accepted. No user ID, document ID, storage
        // path, visibility or policy from the browser is ever interpreted.
        $files = $request->files->all();
        if ($request->query->count() !== 0 || $request->request->count() !== 0
            || array_keys($files) !== ['file'] || !$files['file'] instanceof UploadedFile
            || !str_starts_with(strtolower($request->headers->get('Content-Type', '')), 'multipart/form-data')) {
            return self::failure(400);
        }

        try {
            if (!$this->relations->ownerAvailable($id)) {
                return self::failure(404);
            }
            $operation = $this->relations->beginUpload($id);
        } catch (\DomainException) {
            return self::failure(409);
        } catch (\Exception $error) {
            return $this->unavailable($error);
        }

        try {
            $document = $this->storage->upload($id, $operation, $files['file']);
        } catch (\InvalidArgumentException $error) {
            // Documents validation failures occur before its durable reservation.
            try {
                $this->relations->cancelUnstartedUpload($id, $operation);
            } catch (\Exception $failure) {
                return $this->unavailable($failure);
            }
            return self::failure(
                $error->getMessage() === 'documents.upload.too_large' ? 413 : 400,
                $this->errors->translate($error, $request->getPreferredLanguage(['en', 'fr']) ?? 'en'),
            );
        } catch (\Exception $error) {
            // Retain creation evidence for maintenance on an ambiguous failure.
            return $this->unavailable($error);
        }

        try {
            $status = $reauthorize();
            if ($status !== 200) {
                $this->relations->abandonUpload($id, $operation, $document);
                $this->cleanup($operation);
                return self::failure($status);
            }

            try {
                $cleanup = $this->relations->attach($id, $operation, $document);
            } catch (\DomainException) {
                // A definite business rejection rolled back the attach. The
                // known completed upload can be queued for safe compensation.
                $this->relations->abandonUpload($id, $operation, $document);
                $this->cleanup($operation);
                return self::failure(409);
            }
        } catch (\Exception $error) {
            // Never guess that an ambiguous database commit rolled back.
            return $this->unavailable($error);
        }

        $this->cleanup($cleanup);

        return self::reply(['data' => self::present($document)]);
    }

    private function remove(Request $request, int $id): Response
    {
        if (!$this->emptyRequest($request)) {
            return self::failure(400);
        }
        try {
            if (!$this->relations->ownerAvailable($id)) {
                return self::failure(404);
            }
            $cleanup = $this->relations->detach($id);
        } catch (\DomainException) {
            return self::failure(409);
        } catch (\Exception $error) {
            return $this->unavailable($error);
        }
        $this->cleanup($cleanup);

        return self::reply(['data' => null]);
    }

    private function cleanup(?string $operation): void
    {
        if ($operation === null) {
            return;
        }
        try {
            $this->relations->cleanup($operation);
        } catch (\Exception $error) {
            // The business mutation already committed. Keep the durable intent
            // and report the maintenance failure without inviting a blind retry.
            $this->logger->error('Avatar cleanup deferred.', ['operation' => $operation, 'exception' => $error]);
        }
    }

    private function unavailable(\Exception $error): JsonResponse
    {
        $this->logger->error('Avatar operation unavailable.', ['exception' => $error]);
        return self::failure(503);
    }

    private function emptyRequest(Request $request): bool
    {
        return $request->query->count() === 0 && $request->request->count() === 0
            && $request->files->count() === 0 && $request->getContent() === '';
    }

    private static function present(Document $document): array
    {
        return [
            'id' => $document->id,
            'originalName' => $document->originalName,
            'mimeType' => $document->mimeType,
            'size' => $document->size,
            'visibility' => $document->visibility->value,
        ];
    }

    private static function failure(int $status, ?string $message = null): JsonResponse
    {
        $error = ['code' => match ($status) {
            400 => 'invalid_request',
            401 => 'unauthorized',
            403 => 'forbidden',
            404 => 'not_found',
            409 => 'conflict',
            413 => 'too_large',
            default => 'unavailable',
        }];
        if ($message !== null) {
            $error['message'] = $message;
        }
        return self::reply(['error' => $error], $status);
    }

    private static function reply(array $payload, int $status = 200): JsonResponse
    {
        return new JsonResponse($payload, $status, ['Cache-Control' => 'no-store', 'X-Content-Type-Options' => 'nosniff']);
    }
}
