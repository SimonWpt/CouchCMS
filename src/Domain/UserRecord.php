<?php

declare(strict_types=1);

namespace CouchCMS\Domain;

use SensitiveParameter;

final readonly class UserRecord
{
    public function __construct(
        public int $id,
        public string $name,
        public string $title,
        public string $email,
        #[SensitiveParameter]
        public string $passwordHash,
        public AccessLevel $accessLevel,
        public bool $disabled = false,
        public bool $system = false,
        public string $activationKey = '',
        public string $passwordResetKey = '',
        public int $failedLogins = 0,
        public int $lastFailed = 0,
        public ?string $registrationDate = null,
    ) {}
}
