<?php

declare(strict_types=1);

namespace SymSvel\Module\Users\Auth;

use SymSvel\Module\Auth\Identity\AppInvitationIdentity;
use SymSvel\Module\Auth\Token\TokenSubject;

/** Auth owns the token; Users owns the atomic account change. */
final readonly class UserInvitationIdentity implements AppInvitationIdentity
{
    public function __construct(private UserPasswordResetIdentity $users) {}

    public function activateInvitation(
        int $userId,
        string $emailHash,
        string $passwordHash,
        \DateTimeImmutable $now,
    ): bool {
        // The Users adapter performs one conditional update inside Auth's token transaction.
        return $this->users->activateInvitation(new TokenSubject('app', $userId), $emailHash, $passwordHash, $now);
    }
}
