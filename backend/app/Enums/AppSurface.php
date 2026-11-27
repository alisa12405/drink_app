<?php

namespace App\Enums;

enum AppSurface: string
{
    case Public = 'public';
    case Admin = 'admin';
    case All = 'all';

    public static function current(): self
    {
        $configured = strtolower(trim((string) config('app.surface', self::All->value)));

        if ($configured === '') {
            return self::All;
        }

        return self::tryFrom($configured) ?? self::Public;
    }

    public function allowsPublic(): bool
    {
        return $this === self::Public || $this === self::All;
    }

    public function allowsAdmin(): bool
    {
        return $this === self::Admin || $this === self::All;
    }

    public function allows(self $required): bool
    {
        return match ($required) {
            self::Public => $this->allowsPublic(),
            self::Admin => $this->allowsAdmin(),
            self::All => $this === self::All,
        };
    }

    public function tokenName(): string
    {
        return match ($this) {
            self::Admin => 'auth:admin',
            self::Public => 'auth:public',
            self::All => 'auth',
        };
    }

    /**
     * @return list<string>
     */
    public function tokenAbilities(): array
    {
        return match ($this) {
            self::Admin => ['surface:admin'],
            self::Public => ['surface:public'],
            self::All => ['*'],
        };
    }

    public function requiredAbility(): ?string
    {
        return match ($this) {
            self::Admin => 'surface:admin',
            self::Public => 'surface:public',
            self::All => null,
        };
    }
}
