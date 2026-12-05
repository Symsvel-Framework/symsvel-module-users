<?php

declare(strict_types=1);

namespace SymSvel\Module\Users\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'symsvel_users')]
#[ORM\UniqueConstraint(name: 'uniq_symsvel_users_email', columns: ['email'])]
class User
{
    /** Non-hash states: neither value can authenticate with password_verify(). */
    public const INVITATION_PENDING_PASSWORD = '!INVITATION_PENDING!';
    public const EXTERNAL_PENDING_PASSWORD = '!EXTERNAL_PASSWORD_PENDING!';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 254)] private string $email;
    #[ORM\Column(name: 'password_hash', length: 255)] private string $passwordHash;
    #[ORM\Column(options: ['default' => true])] private bool $enabled = true;
    #[ORM\Column(name: 'created_at', type: 'datetime_immutable')] private \DateTimeImmutable $createdAt;

    /** ISO 639 language code; deliberately no foreign key to Languages. */
    #[ORM\Column(name: 'language', length: 4, nullable: true)]
    private ?string $language = null;

    #[ORM\Column(name: 'email_verified_at', type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $emailVerifiedAt = null;

    #[ORM\Column(name: 'last_login', type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $lastLogin = null;

    public function getLastLogin(): ?\DateTimeImmutable { return $this->lastLogin; }

    #[ORM\Column(name: 'anonymized_at', type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $anonymizedAt = null;

    public function getAnonymizedAt(): ?\DateTimeImmutable { return $this->anonymizedAt; }

    public function __construct(string $email, string $passwordHash)
    {
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false || strlen($email) > 254 || str_ends_with(strtolower(trim($email)), '@example.invalid')) { throw new \InvalidArgumentException('Invalid user email.'); }
        if (password_get_info($passwordHash)['algoName'] !== 'argon2id') { throw new \InvalidArgumentException('User password must be hashed with Argon2id.'); }
        $this->email = $email;
        $this->passwordHash = $passwordHash;
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getLanguage(): ?string { return $this->language; }

    public function setLanguage(?string $language): void
    {
        if ($this->anonymizedAt !== null) throw new \DomainException('Neutralized user cannot be edited.');
        if ($language !== null) {
            $language = strtolower(trim($language));
            if (preg_match('/^[a-z]{2,4}$/D', $language) !== 1) {
                throw new \InvalidArgumentException('Invalid ISO language code.');
            }
        }
        $this->language = $language;
    }

    public function getId(): ?int { return $this->id; }
    public function getEmail(): string { return $this->email; }
    public function getEmailVerifiedAt(): ?\DateTimeImmutable { return $this->emailVerifiedAt; }
    public function getPasswordHash(): string { return $this->passwordHash; }
    public function hasLocalPassword(): bool { return password_get_info($this->passwordHash)['algoName'] === 'argon2id'; }
    public function isEnabled(): bool { return $this->enabled && $this->anonymizedAt === null; }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }
}
