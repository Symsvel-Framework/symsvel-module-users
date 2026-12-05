<?php

declare(strict_types=1);

namespace SymSvel\Module\Users\Controller;

use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use SymSvel\Module\Acls\Access\BoAccessGate;
use SymSvel\Module\Auth\Identity\EmailVerificationDispatch;
use SymSvel\Module\Auth\Identity\AppInvitationDispatch;
use SymSvel\Module\Users\Service\UserAdministration;
use SymSvel\Module\Users\Service\UserAvatarBusy;
use SymSvel\Module\Users\Entity\User;
use SymSvel\Module\Languages\Service\LanguageCatalog;

/** All actions use BO tokens and explicit ACLs; never App credentials. */
final readonly class BoUsersController
{
    public function __construct(
        private BoAccessGate $access,
        private Connection $connection,
        private UserAdministration $users,
        private EmailVerificationDispatch $confirmation,
        private AppInvitationDispatch $invitations,
        private LoggerInterface $logger,
        private LanguageCatalog $languages,
    ) {
    }

    #[Route('/apibo/users', name: 'symsvel_users_bo_list', methods: ['GET'], format: 'json')]
    public function list(Request $request): JsonResponse
    {
        if (($error = $this->authorize($request, 'list')) !== null) {
            return $error;
        }
        $rows = $this->connection->fetchAllAssociative(
            'SELECT id, email, language, enabled, email_verified_at, created_at, anonymized_at, password_hash FROM symsvel_users ORDER BY id DESC LIMIT 200',
        );
        return self::reply(['data' => array_map(static fn (array $row) => [
            'id' => (int) $row['id'],
            'email' => (string) $row['email'],
            'language' => $row['language'],
            'enabled' => (bool) $row['enabled'],
            'email_verified' => $row['email_verified_at'] !== null,
            'invitation_pending' => $row['email_verified_at'] === null && $row['password_hash'] === User::INVITATION_PENDING_PASSWORD,
            'created_at' => (string) $row['created_at'],
            'anonymized_at' => $row['anonymized_at'],
        ], $rows)]);
    }

    #[Route('/apibo/users', name: 'symsvel_users_bo_create', methods: ['POST'], format: 'json')]
    public function create(Request $request): JsonResponse
    {
        if (($error = $this->authorize($request, 'create')) !== null) {
            return $error;
        }
        $body = self::payload($request);
        if ($body instanceof JsonResponse) {
            return $body;
        }
        if (array_diff(array_keys($body), ['email', 'locale', 'language'])
            || !is_string($body['email'] ?? null)
            || (array_key_exists('language', $body) && !is_string($body['language']))
            || !in_array($body['locale'] ?? 'fr', ['fr', 'en'], true)) {
            return self::error(400);
        }
        try {
            $language = $this->languages->resolveAccountLanguage($body['language'] ?? null);
            $id = $this->users->invite(
                $body['email'], new \DateTimeImmutable('now', new \DateTimeZone('UTC')), $language,
            );
        } catch (\InvalidArgumentException) {
            return self::error(400);
        } catch (\DomainException) {
            return self::error(409);
        }
        $sent = $this->invite($id, $body['email'], $body['locale'] ?? 'fr');
        return self::reply(['id' => $id, 'status' => 'invited', 'invitation_sent' => $sent], 201);
    }

    #[Route('/apibo/users/{id<\d+>}/invitations/resend', name: 'symsvel_users_bo_invitation_resend', methods: ['POST'], format: 'json')]
    public function resend(Request $request, int $id): JsonResponse
    {
        if (($error = $this->authorize($request, 'update')) !== null) return $error;
        $body = self::payload($request);
        if ($body instanceof JsonResponse) return $body;
        if (array_diff(array_keys($body), ['locale'])
            || !in_array($body['locale'] ?? 'fr', ['fr', 'en'], true)) {
            return self::error(400);
        }
        $pending = $this->users->pendingMailbox($id);
        if ($pending === null) return self::error(404);
        $locale = $body['locale'] ?? 'fr';
        if ($pending['invitation']) {
            $sent = $this->invite($id, $pending['email'], $locale);
            return self::reply(['status' => $sent ? 'invitation_resent' : 'mail_unavailable', 'invitation_sent' => $sent]);
        }
        $sent = $this->deliver($pending['email'], $locale, $request);
        return self::reply(['status' => $sent ? 'verification_resent' : 'mail_unavailable', 'invitation_sent' => false, 'confirmation_sent' => $sent]);
    }

    #[Route('/apibo/users/{id<\d+>}', name: 'symsvel_users_bo_update', methods: ['PATCH'], format: 'json')]
    public function update(Request $request, int $id): JsonResponse
    {
        if (($error = $this->authorize($request, 'update')) !== null) {
            return $error;
        }
        $body = self::payload($request);
        if ($body instanceof JsonResponse) {
            return $body;
        }
        if ($body === [] || array_diff(array_keys($body), ['email', 'enabled', 'locale', 'language'])
            || (array_key_exists('email', $body) && !is_string($body['email']))
            || (array_key_exists('enabled', $body) && !is_bool($body['enabled']))
            || (array_key_exists('language', $body) && !is_string($body['language']))
            || !in_array($body['locale'] ?? 'fr', ['fr', 'en'], true)
            || (!array_key_exists('email', $body) && !array_key_exists('enabled', $body) && !array_key_exists('language', $body))) {
            return self::error(400);
        }
        // Determine the pending flow from the current persisted credential after update.
        try {
            $accountLanguage = array_key_exists('language', $body)
                ? $this->languages->resolveAccountLanguage($body['language']) : null;
            $pendingEmail = $this->users->update($id, $body['email'] ?? null, $body['enabled'] ?? null, $accountLanguage);
        } catch (\InvalidArgumentException) {
            return self::error(400);
        } catch (\DomainException) {
            return self::error(409);
        }
        $sent = null;
        if ($pendingEmail !== null) {
            $locale = $body['locale'] ?? 'fr';
            $sent = $this->users->pendingInvitationEmail($id) !== null
                ? $this->invite($id, $pendingEmail, $locale)
                : $this->deliver($pendingEmail, $locale, $request);
        }
        return self::reply(['status' => 'updated', 'confirmation_sent' => $sent]);
    }

    #[Route('/apibo/users/{id<\d+>}', name: 'symsvel_users_bo_delete', methods: ['DELETE'], format: 'json')]
    public function delete(Request $request, int $id): JsonResponse
    {
        if (($error = $this->authorize($request, 'delete')) !== null) {
            return $error;
        }
        try {
            $this->users->delete($id);
        } catch (UserAvatarBusy) {
            return self::error(409);
        } catch (\DomainException) {
            return self::error(404);
        }
        return self::reply(['status' => 'deleted']);
    }

    private function invite(int $id, string $email, string $locale): bool
    {
        try {
            $this->invitations->dispatch(
                $id, strtolower(trim($email)), $locale,
                new \DateTimeImmutable('now', new \DateTimeZone('UTC')),
            );
            return true;
        } catch (\Exception $exception) {
            $this->logger->error('BO user invitation delivery failed.', ['exception' => $exception]);
            return false;
        }
    }

    private function deliver(string $email, string $locale, Request $request): bool
    {
        try {
            return $this->confirmation->dispatch(
                'app', strtolower(trim($email)), $locale, (string) $request->getClientIp(),
                new \DateTimeImmutable('now', new \DateTimeZone('UTC')),
            );
        } catch (\Exception $exception) {
            $this->logger->error('BO user verification delivery failed.', ['exception' => $exception]);
            return false;
        }
    }

    private function authorize(Request $request, string $action): ?JsonResponse
    {
        $decision = $this->access->check($request, 'users', $action);
        return $decision->allowed() ? null : self::error($decision->status);
    }

    /** @return array<string, mixed>|JsonResponse */
    private static function payload(Request $request): array|JsonResponse
    {
        if (!str_starts_with(strtolower($request->headers->get('Content-Type', '')), 'application/json')) {
            return self::error(415);
        }
        $raw = $request->getContent();
        if (strlen($raw) > 8192) {
            return self::error(400);
        }
        try {
            $body = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return self::error(400);
        }
        return is_array($body) && !array_is_list($body) ? $body : self::error(400);
    }

    private static function error(int $status): JsonResponse
    {
        return self::reply(['error' => ['code' => match ($status) {
            400 => 'invalid_request', 401 => 'unauthorized', 403 => 'forbidden',
            404 => 'not_found', 409 => 'conflict', 415 => 'unsupported_media_type',
            default => 'unavailable',
        }]], $status);
    }

    private static function reply(array $body, int $status = 200): JsonResponse
    {
        $response = new JsonResponse($body, $status);
        $response->headers->set('Cache-Control', 'no-store');
        $response->headers->set('Pragma', 'no-cache');
        return $response;
    }
}
