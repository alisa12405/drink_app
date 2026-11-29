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

    public function tokenNamePrefix(): string
    {
        return $this->tokenName();
    }

    public function tokenNameForDevice(?string $userAgent = null, ?string $deviceName = null): string
    {
        $prefix = $this->tokenName();
        $label = $this->resolveDeviceLabel($userAgent, $deviceName);

        if ($label === null) {
            return $prefix;
        }

        return mb_substr("{$prefix} | {$label}", 0, 120);
    }

    private function resolveDeviceLabel(?string $userAgent, ?string $deviceName): ?string
    {
        $explicit = trim((string) preg_replace('/\s+/', ' ', (string) $deviceName));
        if ($explicit !== '') {
            return mb_substr($explicit, 0, 60);
        }

        $ua = trim((string) $userAgent);
        if ($ua === '' || strcasecmp($ua, 'Symfony') === 0) {
            return null;
        }

        $browser = match (true) {
            str_contains($ua, 'Edg/') => 'Edge',
            str_contains($ua, 'OPR/'), str_contains($ua, 'Opera') => 'Opera',
            str_contains($ua, 'Chrome/') => 'Chrome',
            str_contains($ua, 'Firefox/') => 'Firefox',
            str_contains($ua, 'Safari/') && str_contains($ua, 'Version/') => 'Safari',
            str_contains($ua, 'Playwright') => 'Playwright',
            str_contains($ua, 'k6/') => 'k6',
            str_contains($ua, 'curl/') => 'curl',
            str_contains($ua, 'Postman') => 'Postman',
            default => null,
        };

        $os = match (true) {
            str_contains($ua, 'Android') => 'Android',
            str_contains($ua, 'iPhone'), str_contains($ua, 'iPad') => 'iOS',
            str_contains($ua, 'Windows') => 'Windows',
            str_contains($ua, 'Macintosh'), str_contains($ua, 'Mac OS') => 'macOS',
            str_contains($ua, 'Linux') => 'Linux',
            default => null,
        };

        if ($browser !== null && $os !== null) {
            return "{$browser} / {$os}";
        }

        if ($browser !== null) {
            return $browser;
        }

        if ($os !== null) {
            return $os;
        }

        $clean = trim((string) preg_replace('/\s+/', ' ', $ua));

        return $clean !== '' ? mb_substr($clean, 0, 60) : null;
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
