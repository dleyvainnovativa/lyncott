<?php

namespace App\Services;

use Illuminate\Support\Facades\Log;

/**
 * Resolves Smartker user ids from the user/get-all directory, matching an
 * employee's autorizador by email. The directory is fetched once per request
 * (cached statically) so a multi-card submission hits Smartker only once.
 *
 * Any failure (missing keys, auth error, non-200) degrades to an empty
 * directory: idByEmail then returns null and the caller falls back to the
 * configured default autorizador.
 */
class SmartkerUsers
{
    private static ?array $cache = null;

    /** @return array<int,array> the Smartker user directory (empty on any failure). */
    public static function all(): array
    {
        if (self::$cache !== null) {
            return self::$cache;
        }

        try {
            self::$cache = SmartkerClient::users();
        } catch (\Throwable $e) {
            Log::warning('Smartker users fetch failed', ['error' => $e->getMessage()]);
            self::$cache = [];
        }

        return self::$cache;
    }
    /** @return array<int,array> the Smartker user directory (empty on any failure). */
    public static function getAll(): array
    {
        if (self::$cache !== null) {
            return self::$cache;
        }

        try {
            self::$cache = SmartkerClient::users();
            return self::$cache;
        } catch (\Throwable $e) {
            Log::warning('Smartker users fetch failed', ['error' => $e->getMessage()]);
            self::$cache = [];
        }

        return self::$cache;
    }

    /** Smartker user id whose email matches $email (case-insensitive), or null. */
    public static function idByEmail(?string $email): ?int
    {
        $email = strtolower(trim((string) $email));
        if ($email === '') {
            return null;
        }

        foreach (self::all() as $u) {
            if (strtolower(trim((string) ($u['email'] ?? ''))) === $email) {
                $id = (int) ($u['id'] ?? 0);
                return $id ?: null;
            }
        }

        return null;
    }

    /** Reset the per-request cache (used between unrelated submissions / tests). */
    public static function flush(): void
    {
        self::$cache = null;
    }
}
