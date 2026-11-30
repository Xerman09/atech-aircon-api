<?php
declare(strict_types=1);

namespace App\Auth;

/** The authenticated principal for the current request. */
final class AuthContext
{
    public const SUPER_ADMIN = 'super_admin';
    public const BUSINESS_ADMIN = 'business_admin';
    public const STAFF = 'staff';

    public function __construct(
        public readonly int $userId,
        public readonly ?int $businessId,
        public readonly string $role,
        public readonly int $tokenId,
        public readonly string $email,
        public readonly string $fullName,
    ) {
    }

    public function isSuperAdmin(): bool
    {
        return $this->role === self::SUPER_ADMIN;
    }

    /** @param list<string> $roles */
    public function hasRole(array $roles): bool
    {
        return in_array($this->role, $roles, true);
    }
}
