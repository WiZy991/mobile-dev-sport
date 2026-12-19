<?php

declare(strict_types=1);

namespace App\Service\Auth;

final class EmailLoginTicket
{
    public const PREFIX = 'login_';
    public const DEFAULT_BRIDGE = 'dobrozal://auth/callback';

    /** @var list<string> */
    public const ALLOWED_BRIDGES = [
        'dobrozal://auth/callback',
        'worldfitness://auth/callback',
        'academywrestling://auth/callback',
    ];

    public static function create(): string
    {
        return self::PREFIX . bin2hex(random_bytes(24));
    }

    public static function isLoginTicket(string $token): bool
    {
        $token = trim($token);

        return str_starts_with($token, self::PREFIX) && strlen($token) <= 64;
    }

    public static function resolveAppBridge(?string $requested): string
    {
        $requested = trim((string) $requested);
        if ($requested !== '' && in_array($requested, self::ALLOWED_BRIDGES, true)) {
            return $requested;
        }

        $scheme = strtolower($requested);
        if ($scheme !== '' && !str_contains($scheme, '://')) {
            $fromScheme = $scheme . '://auth/callback';
            if (in_array($fromScheme, self::ALLOWED_BRIDGES, true)) {
                return $fromScheme;
            }
        }

        return self::DEFAULT_BRIDGE;
    }

    public static function appCallbackUrl(string $bridge, string $ticket): string
    {
        $bridge = self::resolveAppBridge($bridge);
        $sep = str_contains($bridge, '?') ? '&' : '?';

        return $bridge . $sep . 'email_ticket=' . rawurlencode($ticket);
    }

    public static function schemeFromBridge(string $bridge): string
    {
        $bridge = self::resolveAppBridge($bridge);
        $scheme = parse_url($bridge, PHP_URL_SCHEME);

        return is_string($scheme) && $scheme !== '' ? $scheme : 'dobrozal';
    }
}
